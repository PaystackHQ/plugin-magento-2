'use strict';

// Loads the real method renderer with stand-ins for the Magento modules it depends on.

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const RENDERER = path.resolve(
    __dirname,
    '../../../view/frontend/web/js/view/payment/method-renderer/pstk_paystack-method.js'
);
const STORE = 'https://store.test/';
const HTML_ENTITIES = {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#x27;', '`': '&#x60;'};

/**
 * A checkout page with the Paystack method selected.
 *
 * @param {Object} [options]
 * @param {*}      [options.orderId]    What placing the order returns
 * @param {Object} [options.config]     Overrides for checkoutConfig.payment.pstk_paystack, or null for none
 * @param {Object} [options.popupFault] `construct` to make PaystackPop throw, `open(params)` to run
 *                                      inside newTransaction
 */
function checkout(options = {}) {
    const page = {
        loader: 0,
        allowed: true,
        redirects: [],
        successRedirects: 0,
        sdkRequests: [],
        requests: [],
        popups: [],
        alerts: [],
        errors: [],
        timers: []
    };
    const orderId = 'orderId' in options ? options.orderId : '42';
    const fault = options.popupFault || {};

    const window = {
        checkoutConfig: {
            formKey: 'FORM_KEY',
            payment: {}
        },
        location: {replace: url => page.redirects.push(url)}
    };
    if (options.config !== null) {
        window.checkoutConfig.payment.pstk_paystack = Object.assign({
            integration_type: 'inline',
            api_url: STORE + 'rest/',
            integration_type_standard_url: STORE + 'paystack/payment/setup',
            recreate_quote_url: STORE + 'paystack/payment/recreate'
        }, options.config);
    }

    const redirectOnSuccess = {execute: () => page.successRedirects++};
    const paymentComponent = {
        redirectAfterPlaceOrder: true,
        isPlaceOrderActionAllowed(value) {
            if (value !== undefined) {
                page.allowed = value;
            }
            return page.allowed;
        },
        messageContainer: {addErrorMessage: error => page.errors.push(error.message)},
        getPlaceOrderDeferredObject() {
            const deferred = {done: callback => (callback(orderId), deferred)};
            return deferred;
        }
    };

    const modules = {
        jquery: {
            ajax(settings) {
                const request = {settings};
                const promise = {
                    done: callback => (request.done = callback, promise),
                    fail: callback => (request.fail = callback, promise)
                };
                page.requests.push(request);
                return promise;
            }
        },
        underscore: {
            escape: text => String(text).replace(/[&<>"'`]/g, character => HTML_ENTITIES[character]),
            extend: Object.assign
        },
        'mage/url': {build: url => (url.startsWith(STORE) ? url : STORE + url)},
        'Magento_Checkout/js/view/payment/default': {
            extend(properties) {
                return Object.assign({}, paymentComponent, properties, {
                    getPlaceOrderDeferredObject() {
                        this._super = paymentComponent.getPlaceOrderDeferredObject;
                        return properties.getPlaceOrderDeferredObject.call(this);
                    }
                });
            }
        },
        'Magento_Checkout/js/action/place-order': {},
        'Magento_Checkout/js/model/payment/additional-validators': {},
        'Magento_Checkout/js/model/full-screen-loader': {
            startLoader: () => page.loader++,
            stopLoader: () => page.loader--
        },
        'Magento_Checkout/js/action/redirect-on-success': redirectOnSuccess,
        'Magento_Ui/js/modal/alert': alert => page.alerts.push(alert)
    };

    let component;
    vm.runInNewContext(fs.readFileSync(RENDERER, 'utf8'), {
        window,
        console: {error() {}},
        setTimeout: callback => page.timers.push(callback),
        define(dependencies, factory) {
            component = factory(...dependencies.map(name => {
                assert.ok(name in modules, 'no stand-in for ' + name);
                return modules[name];
            }));
        },
        require: (names, loaded, failed) => page.sdkRequests.push({names, loaded, failed})
    }, {filename: RENDERER});

    function PaystackPop() {
        if (fault.construct) {
            throw new Error('PaystackPop failed');
        }
        this.newTransaction = params => {
            page.popups.push(params);
            if (fault.open) {
                fault.open(params);
            }
        };
    }

    return Object.assign(page, {
        component,
        window,

        // The sequence core's placeOrder() runs, including the unconditional re-enable.
        placeOrder() {
            component.isPlaceOrderActionAllowed(false);
            component.getPlaceOrderDeferredObject();
            component.afterPlaceOrder();
            if (component.redirectAfterPlaceOrder) {
                redirectOnSuccess.execute();
            }
            component.isPlaceOrderActionAllowed(true);
        },
        loadSdk() {
            window.PaystackPop = PaystackPop;
            page.sdkRequests[0].loaded();
        },
        answer(body) {
            page.requests.at(-1).done(body);
        },
        failRequest() {
            page.requests.at(-1).fail();
        },
        // Core's alert widget runs `always` twice for one close.
        closeAlert() {
            const {actions} = page.alerts.at(-1);
            actions.always();
            actions.always();
        },
        runTimers() {
            page.timers.splice(0).forEach(callback => callback());
        }
    });
}

module.exports = {checkout, STORE};
