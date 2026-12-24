define(
        [
            "jquery",
            'underscore',
            'mage/url',
            "Magento_Checkout/js/view/payment/default",
            "Magento_Checkout/js/action/place-order",
            "Magento_Checkout/js/model/payment/additional-validators",
            "Magento_Checkout/js/model/full-screen-loader",
            "Magento_Checkout/js/action/redirect-on-success",
            'Magento_Ui/js/modal/alert'
        ],
        function (
                $,
                _,
                mageUrl,
                Component,
                placeOrderAction,
                additionalValidators,
                fullScreenLoader,
                redirectOnSuccessAction,
                alert
                ) {
            'use strict';

            // Client-side fallback only: shown when the server's own tailored
            // `message` is unavailable (parse failure, network failure, or a
            // response that omits it). One copy, referenced everywhere it's needed.
            var PAYMENT_UNCONFIRMED_MESSAGE =
                "We could not confirm your payment. Please do not pay again — contact support with your order number.";

            var START_FAILED_MESSAGE = "We could not start your payment. Please try again.";
            var SDK_FAILED_MESSAGE =
                "Unable to load Paystack. Please check your internet connection and try again.";
            var STOPPED_MESSAGE =
                "We could not start payment for this order. Please contact support with your order number.";
            var TRANSFER_PENDING_MESSAGE =
                "Your bank transfer is being confirmed. Please do not pay again. " +
                "A confirmation email will follow once it arrives.";

            return Component.extend({
                defaults: {
                    template: 'Pstk_Paystack/payment/pstk_paystack'
                },

                redirectAfterPlaceOrder: false,

                isActive: function () {
                    return true;
                },

                /**
                 * Provide redirect to page
                 */
                redirectToCustomAction: function (url) {
                    fullScreenLoader.startLoader();
                    window.location.replace(mageUrl.build(url));
                },

                /**
                 * Core calls afterPlaceOrder() with no arguments, so capture the
                 * placed order's entity id (the payment-information response) here.
                 * The server only compares it, to check that it is acting on the
                 * order this tab placed.
                 *
                 * @override
                 */
                getPlaceOrderDeferredObject: function () {
                    var self = this;
                    this.paystackOrderId = null;
                    return this._super().done(function (orderId) {
                        self.paystackOrderId = /^[1-9]\d*$/.test(String(orderId)) ? String(orderId) : null;
                    });
                },

                /**
                 * @override
                 */
                afterPlaceOrder: function () {
                    var checkoutConfig = window.checkoutConfig;
                    var paystackConfiguration = checkoutConfig.payment && checkoutConfig.payment.pstk_paystack;

                    if (!paystackConfiguration) {
                        this.messageContainer.addErrorMessage({
                            message: "Paystack configuration is missing. Please contact support."
                        });
                        this.isPlaceOrderActionAllowed(true);
                        return;
                    }

                    if (paystackConfiguration.integration_type == 'standard') {
                        this.redirectToCustomAction(paystackConfiguration.integration_type_standard_url);
                        return;
                    }

                    var placedOrderId = this.paystackOrderId;
                    this.paystackOrderId = null;

                    var attemptConfiguration = _.extend({}, paystackConfiguration, {
                        recreate_quote_url: this.withOrderId(paystackConfiguration.recreate_quote_url, placedOrderId)
                    });

                    this.startInlinePayment(attemptConfiguration, placedOrderId);
                },

                withOrderId: function (url, orderId) {
                    if (!orderId) {
                        return url;
                    }
                    return url + (url.indexOf('?') === -1 ? '?' : '&') + 'order_id=' + orderId;
                },

                // Core re-enables Place Order as soon as afterPlaceOrder() returns,
                // so it can only be disabled from these callbacks.
                startInlinePayment: function (paystackConfiguration, orderId) {
                    var _this = this;
                    fullScreenLoader.startLoader();

                    require(['paystack'], function () {
                        _this.isPlaceOrderActionAllowed(false);
                        if (typeof window.PaystackPop !== 'function') {
                            _this.restartCheckout(paystackConfiguration, SDK_FAILED_MESSAGE);
                            return;
                        }
                        _this.requestTransaction(paystackConfiguration, orderId);
                    }, function () {
                        _this.isPlaceOrderActionAllowed(false);
                        _this.restartCheckout(paystackConfiguration, SDK_FAILED_MESSAGE);
                    });
                },

                requestTransaction: function (paystackConfiguration, orderId) {
                    var _this = this;
                    var data = {form_key: window.checkoutConfig.formKey};
                    if (orderId) {
                        data.order_id = orderId;
                    }

                    $.ajax({
                        method: 'POST',
                        url: mageUrl.build('paystack/payment/initialize'),
                        data: data,
                        dataType: 'json',
                        // Above the server's worst case of about 50 s.
                        timeout: 60000
                    }).done(function (response) {
                        _this.handleTransaction(paystackConfiguration, response || {});
                    }).fail(function () {
                        _this.restartCheckout(paystackConfiguration, START_FAILED_MESSAGE);
                    });
                },

                handleTransaction: function (paystackConfiguration, response) {
                    if (response.outcome === 'ready'
                            && typeof response.access_code === 'string' && response.access_code
                            && typeof response.reference === 'string' && response.reference
                            && /^[1-9]\d*$/.test(String(response.quote_id))) {
                        this.openPopup(paystackConfiguration, response.access_code, response.reference, response.quote_id);
                    } else if (response.outcome === 'paid') {
                        redirectOnSuccessAction.execute();
                    } else if (response.outcome === 'stop') {
                        fullScreenLoader.stopLoader();
                        this.showAlert(response.message || STOPPED_MESSAGE);
                    } else {
                        this.restartCheckout(
                            paystackConfiguration,
                            (response.outcome === 'restart' && response.message) || START_FAILED_MESSAGE
                        );
                    }
                },

                openPopup: function (paystackConfiguration, accessCode, reference, quoteId) {
                    var _this = this;
                    var calledBack = false;
                    var paid = false;
                    var transferPending = false;

                    try {
                        // Not resumeTransaction(): that drops the pending-transfer callback.
                        new window.PaystackPop().newTransaction({
                            accessCode: accessCode,
                            onSuccess: function () {
                                calledBack = true;
                                paid = true;
                                // The server's reference: the popup can call this without one.
                                _this.verifyPayment(paystackConfiguration, reference, quoteId);
                            },
                            onCancel: function () {
                                calledBack = true;
                                // For a pending transfer the SDK calls this first and the pending
                                // callback right after, so decide on the next tick.
                                setTimeout(function () {
                                    if (!paid && !transferPending) {
                                        _this.redirectToCustomAction(paystackConfiguration.recreate_quote_url);
                                    }
                                }, 0);
                            },
                            onBankTransferConfirmationPending: function () {
                                calledBack = true;
                                transferPending = true;
                                _this.showAlert(TRANSFER_PENDING_MESSAGE, function () {
                                    redirectOnSuccessAction.execute();
                                });
                            }
                        });
                    } catch (e) {
                        // A callback may have run, so money may have moved: never restart then.
                        if (calledBack) {
                            throw e;
                        }
                        console.error('Paystack popup failed to open:', e);
                        this.restartCheckout(paystackConfiguration, START_FAILED_MESSAGE);
                        return;
                    }

                    fullScreenLoader.stopLoader();
                },

                verifyPayment: function (paystackConfiguration, reference, quoteId) {
                    var _this = this;
                    // Invariant: everything below this point runs AFTER Paystack has
                    // taken the customer's money, so this handler fails closed — only
                    // an explicit `data.final === false` from the verify response
                    // lets the customer try again; allowing it on anything else invites
                    // a double charge.
                    fullScreenLoader.startLoader();
                    $.ajax({
                        method: "GET",
                        url: paystackConfiguration.api_url + "V1/paystack/verify/" + encodeURIComponent(reference)
                            + "_-~-_" + quoteId,
                        dataType: 'text'
                    }).done(function (data) {
                        try {
                            data = JSON.parse(data);
                            if (typeof data === 'string') {
                                data = JSON.parse(data);
                            }
                            if (!data) {
                                throw new Error('Empty verification response');
                            }
                        } catch (e) {
                            console.error('Payment verification JSON parse error:', e);
                            fullScreenLoader.stopLoader();
                            // Can't prove the charge failed — terminal by default.
                            _this.showAlert(PAYMENT_UNCONFIRMED_MESSAGE);
                            return;
                        }

                        if (data.status && data.data && data.data.status === "success") {
                            redirectOnSuccessAction.execute();
                            return;
                        }

                        if (data.final === false) {
                            // Only an explicit "not terminal" from the server allows a
                            // retry. The server owns that classification (see
                            // TransactionValidator::isTerminalForCustomer) so a reason
                            // added there later cannot silently become retryable here.
                            // The comparison is against false, not a truthy check on
                            // `final`: a missing or mangled field must fail closed.
                            _this.restartCheckout(
                                paystackConfiguration,
                                data.message || "Payment verification failed. Please try again."
                            );
                            return;
                        }

                        fullScreenLoader.stopLoader();

                        // Terminal: money moved, or its fate is unknown. Leave the
                        // button disabled — re-enabling it invites a double charge.
                        // The server always sends a tailored `message` for the reason
                        // it classified, so show that, falling back to a generic
                        // literal only if the server ever omits it.
                        _this.showAlert(data.message || PAYMENT_UNCONFIRMED_MESSAGE);
                    }).fail(function () {
                        fullScreenLoader.stopLoader();
                        // A 5xx/timeout on verify proves nothing about the charge —
                        // terminal by default.
                        _this.showAlert(PAYMENT_UNCONFIRMED_MESSAGE);
                    });
                },

                // The order is already placed, so paying again needs Recreate to restore the cart.
                restartCheckout: function (paystackConfiguration, message) {
                    var _this = this;
                    fullScreenLoader.stopLoader();
                    this.showAlert(message, function () {
                        _this.redirectToCustomAction(paystackConfiguration.recreate_quote_url);
                    });
                },

                showAlert: function (message, onClose) {
                    var closed = false;

                    alert({
                        content: _.escape(message),
                        actions: {
                            // Core's alert widget calls this twice for one close.
                            always: function () {
                                if (!closed && onClose) {
                                    closed = true;
                                    onClose();
                                }
                            }
                        }
                    });
                }
            });
        }
);
