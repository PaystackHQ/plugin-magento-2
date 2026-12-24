'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const {checkout, STORE} = require('./checkout.js');

const {describe} = test;
const READY = {outcome: 'ready', access_code: 'ACCESS', reference: 'REFERENCE', quote_id: '7'};
const RECREATE = STORE + 'paystack/payment/recreate';
const START_FAILED = 'We could not start your payment. Please try again.';
const SDK_FAILED = 'Unable to load Paystack. Please check your internet connection and try again.';
const STOPPED = 'We could not start payment for this order. Please contact support with your order number.';
const UNCONFIRMED = 'We could not confirm your payment. Please do not pay again \u2014 '
    + 'contact support with your order number.';
const HTML = '<img src=x onerror="a()"> & \'b\'';
const ESCAPED_HTML = '&lt;img src=x onerror=&quot;a()&quot;&gt; &amp; &#x27;b&#x27;';

const plain = value => JSON.parse(JSON.stringify(value));
const readyWithout = field => Object.fromEntries(Object.entries(READY).filter(([name]) => name !== field));

function awaitingInitialize(options) {
    const page = checkout(options);
    page.placeOrder();
    page.loadSdk();
    return page;
}

function popupOpen(options) {
    const page = awaitingInitialize(options);
    page.answer(READY);
    return page;
}

function verifying(options) {
    const page = popupOpen(options);
    page.popups[0].onSuccess();
    return page;
}

// Nothing navigates and Place Order stays disabled, whether or not the modal is closed.
function assertStaysPut(page, message) {
    assert.equal(page.alerts.length, 1);
    assert.equal(page.alerts[0].content, message);
    assert.deepEqual(page.errors, []);
    assert.equal(page.loader, 0);
    page.closeAlert();
    page.runTimers();
    assert.deepEqual(page.redirects, []);
    assert.equal(page.successRedirects, 0);
    assert.equal(page.allowed, false);
}

function assertRestart(page, message) {
    assert.equal(page.alerts.length, 1);
    assert.equal(page.alerts[0].content, message);
    assert.equal(page.loader, 0);
    assert.equal(page.allowed, false);
    assert.deepEqual(page.redirects, [], 'not before the message is closed');
    page.closeAlert();
    assert.deepEqual(page.redirects, [RECREATE + '?order_id=42']);
}

describe('placing the order', () => {
    test('loads the SDK before asking the server, with the button disabled and the loader on', () => {
        const page = checkout();
        page.placeOrder();

        assert.deepEqual(plain(page.sdkRequests[0].names), ['paystack']);
        assert.equal(page.requests.length, 0);
        assert.equal(page.loader, 1);

        page.loadSdk();

        assert.equal(page.requests.length, 1);
        assert.equal(page.allowed, false);
        assert.equal(page.loader, 1);
    });

    test('does not go to the success page just because the order was placed', () => {
        const page = checkout();
        page.placeOrder();

        assert.equal(page.successRedirects, 0);
    });

    test('posts the form key and the placed order id', () => {
        const {settings} = awaitingInitialize().requests[0];

        assert.equal(settings.method, 'POST');
        assert.equal(settings.url, STORE + 'paystack/payment/initialize');
        assert.deepEqual(plain(settings.data), {form_key: 'FORM_KEY', order_id: '42'});
        assert.equal(settings.contentType, undefined, 'form encoded');
        assert.equal(settings.dataType, 'json');
        assert.equal(settings.timeout, 60000);
    });

    test('leaves order_id out when the order id is unknown', () => {
        const {settings} = awaitingInitialize({orderId: 'not-an-id'}).requests[0];

        assert.deepEqual(plain(settings.data), {form_key: 'FORM_KEY'});
    });

    test('sends the standard integration to the setup page', () => {
        const page = checkout({config: {integration_type: 'standard'}});
        page.placeOrder();

        assert.deepEqual(page.redirects, [STORE + 'paystack/payment/setup']);
        assert.equal(page.sdkRequests.length, 0);
    });

    test('reports a missing configuration and leaves the button usable', () => {
        const page = checkout({config: null});
        page.placeOrder();

        assert.deepEqual(page.errors, ['Paystack configuration is missing. Please contact support.']);
        assert.equal(page.allowed, true);
        assert.equal(page.sdkRequests.length, 0);
    });
});

describe('the initialize answer', () => {
    test('ready opens the popup with the access code', () => {
        const page = popupOpen();

        assert.equal(page.popups.length, 1);
        assert.equal(page.popups[0].accessCode, 'ACCESS');
        assert.deepEqual(
            Object.keys(page.popups[0]).sort(),
            ['accessCode', 'onBankTransferConfirmationPending', 'onCancel', 'onSuccess']
        );
        assert.equal(page.loader, 0);
        assert.equal(page.allowed, false);
    });

    test('ready accepts a numeric quote_id', () => {
        const page = awaitingInitialize();
        page.answer({...READY, quote_id: 7});

        assert.equal(page.popups.length, 1);
    });

    test('paid goes to the success page', () => {
        const page = awaitingInitialize();
        page.answer({outcome: 'paid'});

        assert.equal(page.successRedirects, 1);
        assert.equal(page.popups.length, 0);
        assert.equal(page.alerts.length, 0);
        assert.equal(page.allowed, false);
    });

    test('restart shows the message, then recreates the cart', () => {
        const page = awaitingInitialize();
        page.answer({outcome: 'restart', message: 'Paystack said no.'});

        assertRestart(page, 'Paystack said no.');
    });

    test('restart without a message shows a generic one', () => {
        const page = awaitingInitialize();
        page.answer({outcome: 'restart'});

        assertRestart(page, START_FAILED);
    });

    test('stop keeps the message on screen and never recreates the cart', () => {
        const page = awaitingInitialize();
        page.answer({outcome: 'stop', message: 'Already being paid.'});

        assert.equal(page.popups.length, 0);
        assertStaysPut(page, 'Already being paid.');
    });

    test('stop without a message shows a generic one', () => {
        const page = awaitingInitialize();
        page.answer({outcome: 'stop'});

        assertStaysPut(page, STOPPED);
    });

    const unusable = {
        'an empty body': null,
        'a text body': 'oops',
        'an unknown outcome': {outcome: 'later', message: 'ignored'},
        'ready without access_code': readyWithout('access_code'),
        'ready with an empty access_code': {...READY, access_code: ''},
        'ready with a non-string access_code': {...READY, access_code: 5},
        'ready without reference': readyWithout('reference'),
        'ready with an empty reference': {...READY, reference: ''},
        'ready with a non-string reference': {...READY, reference: 5},
        'ready without quote_id': readyWithout('quote_id'),
        'ready with quote_id 0': {...READY, quote_id: 0}
    };
    for (const [name, body] of Object.entries(unusable)) {
        test(`${name} restarts`, () => {
            const page = awaitingInitialize();
            page.answer(body);

            assert.equal(page.popups.length, 0);
            assertRestart(page, START_FAILED);
        });
    }

    test('a failed request (HTTP error, timeout, unreadable body) restarts', () => {
        const page = awaitingInitialize();
        page.failRequest();

        assertRestart(page, START_FAILED);
    });
});

describe('loading and opening the popup', () => {
    test('a failed SDK load restarts without asking the server', () => {
        const page = checkout();
        page.placeOrder();
        page.sdkRequests[0].failed();

        assert.equal(page.requests.length, 0);
        assertRestart(page, SDK_FAILED);
    });

    test('an SDK without PaystackPop restarts without asking the server', () => {
        const page = checkout();
        page.placeOrder();
        page.sdkRequests[0].loaded();

        assert.equal(page.requests.length, 0);
        assertRestart(page, SDK_FAILED);
    });

    test('a PaystackPop that cannot be built restarts', () => {
        const page = popupOpen({popupFault: {construct: true}});

        assertRestart(page, START_FAILED);
    });

    test('a newTransaction that throws restarts', () => {
        const page = popupOpen({popupFault: {open: () => {
            throw new Error('cannot open');
        }}});

        assertRestart(page, START_FAILED);
    });

    test('a throw after a callback has run does not restart', () => {
        const fault = {open: params => {
            params.onBankTransferConfirmationPending();
            throw new Error('late failure');
        }};
        const page = awaitingInitialize({popupFault: fault});

        assert.throws(() => page.answer(READY), /late failure/);
        assert.equal(page.alerts.length, 1, 'only the pending-transfer message');
        assert.deepEqual(page.redirects, []);
    });

    test('a throw after the popup was cancelled leaves the way back to onCancel', () => {
        const fault = {open: params => {
            params.onCancel();
            throw new Error('late failure');
        }};
        const page = awaitingInitialize({popupFault: fault});

        assert.throws(() => page.answer(READY), /late failure/);
        assert.equal(page.alerts.length, 0);
        page.runTimers();
        assert.deepEqual(page.redirects, [RECREATE + '?order_id=42']);
    });

    test('an exception inside onSuccess does not restart, even during newTransaction', () => {
        const page = awaitingInitialize({popupFault: {open: params => params.onSuccess()}});
        page.component.verifyPayment = () => {
            throw new Error('verify failed');
        };

        assert.throws(() => page.answer(READY), /verify failed/);
        assert.equal(page.alerts.length, 0);
        assert.deepEqual(page.redirects, []);
    });
});

describe('closing the popup', () => {
    test('cancel recreates the cart on the next tick', () => {
        const page = popupOpen();
        page.popups[0].onCancel();

        assert.deepEqual(page.redirects, []);
        page.runTimers();
        assert.deepEqual(page.redirects, [RECREATE + '?order_id=42']);
    });

    test('a pending transfer keeps the order and ends on the success page', () => {
        const page = popupOpen();
        // The SDK calls both, in this order, in the same tick.
        page.popups[0].onCancel();
        page.popups[0].onBankTransferConfirmationPending();
        page.runTimers();

        assert.deepEqual(page.redirects, []);
        assert.match(page.alerts[0].content, /being confirmed.*do not pay again.*confirmation email/);
        assert.equal(page.successRedirects, 0, 'not before the message is closed');
        assert.equal(page.allowed, false);

        page.closeAlert();

        assert.equal(page.successRedirects, 1);
        assert.deepEqual(page.redirects, []);
    });

    test('cancel after success does not recreate the cart', () => {
        const page = verifying();
        page.popups[0].onCancel();
        page.runTimers();

        assert.deepEqual(page.redirects, []);
    });

    test('success in the same tick as cancel does not recreate the cart', () => {
        const page = popupOpen();
        page.popups[0].onCancel();
        page.popups[0].onSuccess();
        page.runTimers();

        assert.deepEqual(page.redirects, []);
    });
});

describe('verifying the payment', () => {
    const verified = JSON.stringify({status: true, data: {status: 'success'}});

    test('asks about the reference and the quote the server named', () => {
        const page = verifying();
        const {settings} = page.requests[1];

        assert.equal(settings.method, 'GET');
        assert.equal(settings.url, STORE + 'rest/V1/paystack/verify/REFERENCE_-~-_7');
        assert.equal(settings.dataType, 'text');
        assert.equal(page.loader, 1);
    });

    const successArguments = {
        'nothing': [],
        'an object without a reference': [{status: 'success'}],
        'a different reference': [{reference: 'SOMETHING_ELSE'}]
    };
    for (const [name, args] of Object.entries(successArguments)) {
        test(`uses the server's reference when onSuccess passes ${name}`, () => {
            const page = popupOpen();
            page.popups[0].onSuccess(...args);

            assert.equal(page.requests[1].settings.url, STORE + 'rest/V1/paystack/verify/REFERENCE_-~-_7');
        });
    }

    test('encodes the reference, and only the reference', () => {
        const page = awaitingInitialize();
        page.answer({...READY, reference: 'a b/c?d=e#f%g&h'});
        page.popups[0].onSuccess();

        assert.equal(
            page.requests[1].settings.url,
            STORE + 'rest/V1/paystack/verify/a%20b%2Fc%3Fd%3De%23f%25g%26h_-~-_7'
        );
    });

    for (const [name, body] of Object.entries({'JSON': verified, 'double-encoded JSON': JSON.stringify(verified)})) {
        test(`success as ${name} goes to the success page`, () => {
            const page = verifying();
            page.answer(body);

            assert.equal(page.successRedirects, 1);
            assert.equal(page.requests.length, 2, 'no other request');
            assert.equal(page.alerts.length, 0);
            assert.equal(page.allowed, false);
        });
    }

    test('final: false shows the message, then recreates the cart', () => {
        const page = verifying();
        page.answer(JSON.stringify({status: false, final: false, message: 'Card declined.'}));

        assert.deepEqual(page.errors, []);
        assertRestart(page, 'Card declined.');
    });

    test('final: false without a message shows a generic one', () => {
        const page = verifying();
        page.answer(JSON.stringify({status: false, final: false}));

        assertRestart(page, 'Payment verification failed. Please try again.');
    });

    test('a final failure keeps the server message on screen', () => {
        const page = verifying();
        page.answer(JSON.stringify({status: false, final: true, message: 'Payment is under review.'}));

        assertStaysPut(page, 'Payment is under review.');
    });

    const unconfirmed = {
        'a final failure without a message': '{"status":false,"final":true}',
        'a failure without final': '{"status":false}',
        'final as the string "false"': '{"status":false,"final":"false"}',
        'final as 0': '{"status":false,"final":0}',
        'final as null': '{"status":false,"final":null}',
        'a literal null body': 'null',
        'an empty body': '',
        'an unreadable body': '<html>'
    };
    for (const [name, body] of Object.entries(unconfirmed)) {
        test(`${name} is treated as final`, () => {
            const page = verifying();
            page.answer(body);

            assertStaysPut(page, UNCONFIRMED);
        });
    }

    test('a failed request is treated as final', () => {
        const page = verifying();
        page.failRequest();

        assertStaysPut(page, UNCONFIRMED);
    });
});

describe('server messages are escaped', () => {
    const paths = {
        restart: () => {
            const page = awaitingInitialize();
            page.answer({outcome: 'restart', message: HTML});
            return page;
        },
        stop: () => {
            const page = awaitingInitialize();
            page.answer({outcome: 'stop', message: HTML});
            return page;
        },
        'a final verification failure': () => {
            const page = verifying();
            page.answer(JSON.stringify({status: false, final: true, message: HTML}));
            return page;
        },
        'a retryable verification failure': () => {
            const page = verifying();
            page.answer(JSON.stringify({status: false, final: false, message: HTML}));
            return page;
        }
    };
    for (const [name, reach] of Object.entries(paths)) {
        test(name, () => {
            assert.equal(reach().alerts[0].content, ESCAPED_HTML);
        });
    }
});

describe('every way back to the cart names the placed order', () => {
    const closeMessage = page => page.closeAlert();
    const paths = {
        'cancel': (options) => {
            const page = popupOpen(options);
            page.popups[0].onCancel();
            page.runTimers();
            return page;
        },
        'restart answer': (options) => {
            const page = awaitingInitialize(options);
            page.answer({outcome: 'restart'});
            closeMessage(page);
            return page;
        },
        'failed initialize request': (options) => {
            const page = awaitingInitialize(options);
            page.failRequest();
            closeMessage(page);
            return page;
        },
        'failed SDK load': (options) => {
            const page = checkout(options);
            page.placeOrder();
            page.sdkRequests[0].failed();
            closeMessage(page);
            return page;
        },
        'popup that does not open': (options) => {
            const page = popupOpen({...options, popupFault: {construct: true}});
            closeMessage(page);
            return page;
        },
        'retryable verification failure': (options) => {
            const page = verifying(options);
            page.answer('{"status":false,"final":false}');
            closeMessage(page);
            return page;
        }
    };

    for (const [name, reach] of Object.entries(paths)) {
        test(name, () => {
            assert.deepEqual(reach({}).redirects, [RECREATE + '?order_id=42']);
        });

        test(`${name}, order id unknown`, () => {
            assert.deepEqual(reach({orderId: null}).redirects, [RECREATE]);
        });
    }

    test('extends a URL that already has a query', () => {
        const page = paths.cancel({config: {recreate_quote_url: RECREATE + '?___store=en'}});

        assert.deepEqual(page.redirects, [RECREATE + '?___store=en&order_id=42']);
    });

    test('leaves the shared checkout configuration alone', () => {
        const page = paths.cancel({});

        assert.equal(page.window.checkoutConfig.payment.pstk_paystack.recreate_quote_url, RECREATE);
    });
});
