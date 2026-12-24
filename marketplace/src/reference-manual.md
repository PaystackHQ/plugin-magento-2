# Paystack Payments for Magento 2

Reference Manual

<!-- Version is injected from composer.json at build time. Never hardcode it here. -->

Technical reference for developers and system integrators. For installation
steps see the Installation Guide; for configuring and operating the extension
see the User Guide.

## Module Identity

| Property | Value |
|---|---|
| Module name | `Pstk_Paystack` |
| PHP namespace | `Pstk\Paystack` |
| Composer package | `pstk/paystack-magento2-module` |
| Payment method code | `pstk_paystack` |
| Method model | `Pstk\Paystack\Model\Payment\Paystack` |

## Configuration Paths

All settings are stored under `payment/pstk_paystack/` in Magento configuration.

| Path | Admin field | Default |
|---|---|---|
| `active` | Enabled | `0` |
| `title` | Title | Credit/Debit Cards (powered by Paystack) |
| `integration_type` | Integration Type | `inline` |
| `test_mode` | Test Mode | `1` |
| `test_secret_key` | Test Restricted Key | — |
| `test_webhook_secret` | Test Webhook Signing Secret | — |
| `live_secret_key` | Live Restricted Key | — |
| `live_webhook_secret` | Live Webhook Signing Secret | — |
| `test_public_key`, `live_public_key` | — (hidden, deprecated) | — |
| `debug` | Debug | `1` |
| `sort_order` | Sort Order | `400` |
| `allowspecific` | Payment from Applicable Countries | `0` |
| `specificcountry` | Payment from Specific Countries | — |
| `min_order_total` | Minimum Order Total | `100` |
| `max_order_total` | Maximum Order Total | `500000` |
| `currency` | — | `NGN` |
| `order_status` | — | `pending` |
| `can_use_checkout` | — | `1` |
| `can_use_internal` | — | `0` |

The key paths keep their earlier names, so a value saved by an earlier version stays in use. Keys use the backend model `Model\Config\Backend\ApiKey` and signing secrets use `Model\Config\Backend\WebhookSecret`. Both extend Magento's `Encrypted` model, so values are encrypted at rest and are not readable from the Admin after saving. A value is checked only when it is new. An unchanged value is saved as it is.

The public key paths are only read to fill the deprecated `public_key` entry of the checkout configuration, for checkouts that replace the module's own renderer. To clear one, run `bin/magento config:set payment/pstk_paystack/test_public_key ''`.

### Ways to Set Keys and Secrets

| Route | Behaviour |
|---|---|
| Admin, `config:set` | Checked, then stored encrypted. A new key needs outbound access to `api.paystack.co` |
| `config:set --lock-env`, `config:set --lock-config` | Checked, then written encrypted to `app/etc`. Recommended for deployments that keep settings in files |
| `config:sensitive:set` | Works for signing secrets only, and only after an `app:config:dump` with this version |
| `app:config:dump` | Signing secrets are written to `env.php`, not `config.php`, and those fields become locked. Keys go to `config.php`. Set the secrets separately on each server you deploy to |
| `app:config:import` | A value that is already in use is not checked again |
| `CONFIG__` environment variables, `WriterInterface`, SQL | Not checked. `WriterInterface` and SQL must write the encrypted value. Magento reads encrypted fields from `CONFIG__DEFAULT__` and `CONFIG__WEBSITES__` variables incorrectly, so use `config:set --lock-env` instead |

Never pass `******` on the command line: it is stored as asterisks.

The notices in the settings cover the default and website scopes. They do not cover values set for a single store view or by an environment variable.

`can_use_internal` is `0` deliberately: the method is not offered when creating orders from the Admin.

## Storefront Routes

The module registers the front name `paystack` (route id `pstk_paystack`).

| Route | Controller | Purpose |
|---|---|---|
| `/paystack/payment/initialize` | `Controller\Payment\Initialize` | `POST` only. Creates the transaction for the customer's last order and returns its access code (Inline flow) |
| `/paystack/payment/setup` | `Controller\Payment\Setup` | Initialises a transaction and redirects to Paystack (Redirect flow) |
| `/paystack/payment/callback` | `Controller\Payment\Callback` | Return URL from Paystack; verifies the transaction |
| `/paystack/payment/recreate` | `Controller\Payment\Recreate` | Asks Paystack about the order's inline payments, then cancels an unpaid order, restores the quote and returns to the payment step. An order whose payment may still complete, or could not be checked, is kept. Acts only on an order still in the `new` or `pending_payment` state that was placed with this payment method; anything else is refused, so a settled order cannot be cancelled by this route |
| `/paystack/payment/webhook` | `Controller\Payment\Webhook` | Receives server-to-server events from Paystack |

`Controller\Payment\AbstractPaystackStandard` provides shared quote-loading and messaging used by the Redirect-flow controllers.

### Initialize Response

`/paystack/payment/initialize` takes the order's entity id as `order_id` and needs the customer's checkout session and Magento's form key. It answers with JSON:

| `outcome` | Other fields | What the checkout does |
|---|---|---|
| `ready` | `access_code`, `reference`, `quote_id` | Opens the popup with the access code, then verifies `reference` |
| `paid` | — | Goes to the success page |
| `restart` | `message` | Shows the message, then opens `/paystack/payment/recreate` |
| `stop` | `message` | Shows the message and leaves the order alone |

The amount, currency and email come from the order. The payment is not offered if Paystack would charge another currency or amount.

A custom checkout should use this route and verify with the returned `reference`, because the popup does not report a reference for every payment method.

## REST API

| Method | Route | Access |
|---|---|---|
| GET | `/V1/paystack/verify/:reference` | anonymous |

Serviced by `Pstk\Paystack\Api\PaymentManagementInterface::verifyPayment`. The `reference` segment carries both the Paystack transaction reference and the Magento quote id, joined by the literal separator `_-~-_`: `{paystackReference}_-~-_{quoteId}`. A reference that does not split into exactly two non-empty parts is rejected outright.

The endpoint is anonymous because it is called by the checkout JavaScript immediately after the customer completes an inline payment, before any session guarantee exists. Verification is performed server-side against the Paystack API — the client's claim that payment succeeded is never trusted.

On success the response is `{"status": true, "message": ..., "data": {"status": ..., "reference": ...}}`. The `data` node deliberately carries only those two fields; the full Paystack transaction object is never returned to the browser.

A refusal is `{"status": false, "reason": ..., "final": ..., "message": ...}`, where `reason` is a stable machine-readable code and `final` states whether the customer may be invited to pay again. `final` is `true` whenever money has moved or its fate is unknown — the checkout JavaScript must leave the Place Order button disabled in that case, and treats a missing or unrecognised `final` as `true` so that a new `reason` can never silently re-enable payment.

| `reason` | Meaning | `final` |
|---|---|---|
| `not_successful` | Paystack's record shows the transaction did not succeed | `false` |
| `bad_reference` | The reference in the URL was unusable; no verification was attempted | `false` |
| `in_flight` | Still settling (bank transfer, USSD) — the webhook will confirm it | `true` |
| `amount_mismatch` | The paid amount (or, where Paystack reports it, the amount requested at initialize) did not settle the order total | `true` |
| `currency_mismatch` | Paid in a different currency than the order | `true` |
| `zero_total` | The order total or the paid amount was not a positive figure | `true` |
| `wrong_method` | The order was not placed with this payment method | `true` |
| `mode_mismatch` | The transaction's live/test `domain` did not match this store's configured mode | `true` |
| `malformed` | Paystack's verify response could not be read | `true` |
| `quote_mismatch` | The transaction does not belong to this order's quote | `true` |
| `error` | Verification could not be completed | `true` |

## Events

| Event | Observer | Effect |
|---|---|---|
| `sales_order_place_before` | `Observer\ObserverBeforeSalesOrderPlace` | Suppresses the initial order confirmation email |
| `paystack_payment_verify_after` | `Observer\ObserverAfterPaymentVerify` | Sends the confirmation email |

`paystack_payment_verify_after` is a custom event dispatched by this module. `Model\PaymentSettlement::register()` — not this event or its observer — is what binds the Paystack reference, registers the payment, and advances order state (`total_paid`, invoice, transaction row), before the event is even dispatched. By the time the event reaches `ObserverAfterPaymentVerify`, the order has already been saved; the observer is email-only, gated on `!$order->getEmailSent()`, and does not save the order itself. It is dispatched by all three verification paths — inline REST verification, Redirect callback, and webhook — each passing the settled order instance `register()` returned, not its own stale one. Observe it if you need to hook your own logic to confirmed payment. It is registered in both `etc/frontend/events.xml` (Redirect callback, webhook) and `etc/webapi_rest/events.xml` (the inline REST verification endpoint, which runs in its own DI area) — both registrations are required for every verification path to reach the observer.

`sales_order_place_before` is likewise registered in both areas: `ObserverBeforeSalesOrderPlace` suppresses the initial placement confirmation email until payment verifies, and the inline REST verification endpoint places its order in the `webapi_rest` area just as Redirect callback and webhook place theirs in `frontend` — without both registrations, the inline flow's placement email would never be suppressed while the `paystack_payment_verify_after` registration above still advanced the order, producing a duplicate confirmation email.

## Webhook

Paystack sends `charge.success` events to `/paystack/payment/webhook` as an HTTP POST.

A request whose signature is not valid is answered with `401`, and the reason is logged without the signature or any secret. The transaction is then independently verified against the Paystack API.

### Signature

What is saved for the active mode decides which header is checked:

| Saved | Header checked |
|---|---|
| A signing secret (`whsec_`) | `Paystack-Signature` only. There is no fallback to the older header |
| No signing secret, and a secret key (`sk_`) | `X-Paystack-Signature`: HMAC-SHA512 of the raw body, keyed with the secret key |
| No signing secret, and any other key or none | None. Every request is refused |

`Paystack-Signature` has the form `t=<unix time>,v1=<key id>:<hex>`. While a secret is being replaced it can hold several `v1` entries, and one match is enough. Each hex value is the HMAC-SHA512 of `<t>.<raw body>`, keyed with the whole signing secret, `whsec_` included. A request is refused when `t` differs from the server's clock by more than 300 seconds. All comparisons are timing-safe.

`Gateway\WebhookSignatureVerifier` holds these rules.

Magento's form-key CSRF validation is skipped for this route via `Plugin\CsrfValidatorSkip`, because the request originates from Paystack rather than from a browser session. Signature validation is what authenticates the request.

### Retry semantics

The HTTP status the endpoint returns tells Paystack whether redelivering the event could produce a different outcome, so the two classes must not be confused:

- **`200`** — decided; do not retry. Returned when the transaction genuinely did not settle the order (not successful, amount or currency mismatch, non-positive total), when the payload cannot be parsed or carries no usable reference, when the event type is not one this module handles, and when an order cannot be found for a transaction old enough that no order is ever going to appear for it.
- **`503`** — undecided; please retry. Returned while a transaction is still settling, when Paystack's verify response could not be read, when the Paystack API call itself failed, when Paystack refuses the store's key (at any age of the transaction), and when the order has not been found yet but the transaction is recent enough that an in-flight order save could still be the cause.

Any condition the module does not specifically recognise is treated as undecided and retried, because wrongly reporting a decision consumes Paystack's retry window and can leave a real payment permanently unconfirmed.

When a settlement is refused, or accepted with an overpayment, the module records a comment on the order's status history giving the reason, the amount paid, the amount expected, and the transaction reference. The comment is written once per transaction and reason, so a retried event does not repeat it. A decided refusal of a real (live-mode, successful) charge is only acknowledged with `200` once that comment is saved; until then the endpoint returns `503` so the record is never lost.

A charge for an order that can no longer take it — canceled, closed or complete, or with nothing left due — is refused with reason `order_closed` and acknowledged with `200` once recorded. The comment asks you to refund or reconcile the charge if it is not already reflected on the order, and the module logs it at `critical`. Orders on hold or under payment review are refused with `order_not_payable` and keep being retried, because they may still become payable.

### Order lookup

Redirect payments use the order's increment id as the Paystack reference. Inline payments use `<increment id>-<16 hexadecimal characters>`, so `Model\WebhookOrderResolver` locates the order in this order, first match wins:

1. An order whose increment id equals the reference.
2. A Paystack order the reference is already bound to (a redelivered event).
3. The `orderId` and `quoteId` in the transaction's metadata, naming one Paystack order on that quote — in any state, so a late charge for a cancelled attempt is recorded against that attempt.
4. The `quoteId` alone: the quote's only order, or else its single still-payable Paystack order. When several orders qualify, none is chosen and the event is treated as order-not-found (logged at `error` with the candidate orders).

The store's server sets both metadata ids. A checkout that still creates transactions in the browser supplies them from there, so what bounds their effect is the amount, currency, mode and one-reference-one-order checks every settlement goes through.

## Content Security Policy

Magento enforces CSP on checkout and payment pages by default from 2.4.7 onward. The module ships `etc/csp_whitelist.xml`, the Magento-standard additive mechanism, which adds the following host sources without replacing your existing policy.

| Host | Directive |
|---|---|
| `js.paystack.co` | `script-src`, `connect-src` |
| `api.paystack.co` | `connect-src` |
| `checkout.paystack.com` | `frame-src` |
| `standard.paystack.co` | `frame-src` |

If your store applies a custom CSP outside Magento's mechanism — at a CDN or reverse proxy, for example — these hosts must be allowed there too, or the payment window will be blocked.

## Payment Flows

**Inline.** The order is placed, then checkout JavaScript posts to `/paystack/payment/initialize`. The server creates the transaction and returns an access code, which opens the Paystack window. On success the browser calls the REST verify endpoint above with the server's reference. The module verifies with Paystack and dispatches `paystack_payment_verify_after`.

The quote id and the placed order's id are passed as transaction metadata. That gives the webhook a reliable way to locate the order — including after the customer closed the Paystack window and retried, which cancels the first order and places a new one on the same quote (see Order lookup above).

**Redirect.** `/paystack/payment/setup` initialises the transaction and redirects to Paystack. The customer returns to `/paystack/payment/callback`, which verifies the transaction and dispatches `paystack_payment_verify_after`. A payment that did not succeed ends on Magento's order failure page, which shows the reason.

**Webhook.** Independent of both, and the reason an order still completes when the customer never returns to the store.

## Dependency Injection Scoping

| File | Contents |
|---|---|
| `etc/frontend/di.xml` | Checkout config provider, `PaymentManagementInterface` preference, CSRF-skip plugin |
| `etc/frontend/events.xml` | `sales_order_place_before` and `paystack_payment_verify_after` observers |
| `etc/webapi_rest/di.xml` | `PaymentManagementInterface` preference for REST calls |
| `etc/webapi_rest/events.xml` | `sales_order_place_before` and `paystack_payment_verify_after` observers — required so the inline REST verification endpoint's dispatch reaches them |
| `etc/adminhtml/di.xml` | Intentionally empty |
| `etc/di.xml` | API client dependencies, the key checker, the encrypted and sensitive field registrations |
| `etc/adminhtml/events.xml` | `admin_system_config_save` observer, which checks the saved restricted key again |

`etc/adminhtml/di.xml` is deliberately empty. Registering the frontend bindings in the Admin area caused Adobe Commerce interceptors to fail during Admin order creation. Keep Admin-area DI empty unless you have verified the change against Adobe Commerce, not only Magento Open Source.

## Compatibility

| Item | Supported |
|---|---|
| Magento Open Source | 2.4.x |
| Adobe Commerce | 2.4.x |
| PHP | 8.2+ |
| Multi-address checkout | Enabled (`allow_multiple_address`) |
| Admin order creation | Not supported by design |

## Support

For issues with this extension, use the [issue tracker](https://github.com/PaystackHQ/plugin-magento-2/issues).

For questions about your Paystack account, send a message from [our website](https://paystack.com/contact).
