# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Module Identity

- **Module name**: `Pstk_Paystack`
- **PHP namespace**: `Pstk\Paystack`
- **Composer package**: `pstk/paystack-magento2-module`
- **Magento payment method code**: `pstk_paystack` (constant `Pstk\Paystack\Model\Payment\Paystack::CODE`)
- **Requires**: Magento 2.4.x, PHP 8.2+ per README — but treat that claim as **unverified**: `magento/framework 103.0.9` (the 2.4.9 line) requires `~8.3.0||~8.4.0||~8.5.0`, so PHP 8.2 cannot even install it, and CI covers 8.5 only. `composer.json` has an empty `require: {}`, so none of this is enforced by Composer.

## Build

```bash
# Build zip for Adobe Commerce Marketplace
./build-adobe-zip.sh
# Output: pstk-paystack-magento2-module-<version>.zip
```

`build-adobe-zip.sh` reads the version from `composer.json` and always rebuilds from scratch (removes any stale zip first). Its exclusion list is `.git*`, `.DS_Store`, `.claude/`, `dev/`, `dev-ee/`, `dev-repro/`, `marketplace/`, `vendor/`, `.env`, `.env.sample`, `auth.json`, `CLAUDE.md`, `docs/`, `graphify-out/`, `node_modules/`, `phpunit.xml`, `Test/Unit/`, the build script itself, and prior `*.zip` builds — so `CLAUDE.md`, internal QA artifacts, and tooling caches never ship to Marketplace.

> ⚠️ **Anything added to the repo root after the build script was written must be added to its exclusion list explicitly.** This has already gone wrong once: `dev-ee/` was created after the script and had to be retro-fitted before a release could ship without bundling the entire EE harness. When you add a new top-level directory that is not package content, add its `-x` line **in the same commit**.

### Versioning

The version string lives in **three** places that must be kept in sync on a version bump:
- `composer.json` (`version`) — source of truth used by the build script
- `etc/module.xml` (`setup_version` on `<module>`)
- `README.md` (the **Version:** line)

The Marketplace documentation is deliberately **not** a fourth: `marketplace/bin/build-guide.sh` injects the version from `composer.json` at build time, and no file in `marketplace/src/` contains a version string. Keep it that way.

## Marketplace Listing Collateral

`marketplace/` holds everything uploaded to the Adobe submission that is **not** the extension package, laid out as `src/` (Markdown sources — the tracked originals), `pdf/` (generated, **gitignored** like the package zip), and `bin/` (build script, stdlib-only Markdown converter, print CSS), plus `long-description.md` recording the listing copy.

Three documents are uploaded, matching Adobe's slots: **Installation Guide** (getting it installed), **User Guide** (configuring and operating), **Reference Manual** (config paths, routes, events, webhook signature, CSP hosts, DI scoping). They must stay distinct — the marketing review guidelines reject duplicate documents while also requiring documentation to cover all features, so content belongs in exactly one and is cross-referenced from the others.

Regenerate with `./marketplace/bin/build-guide.sh` (needs `python3` and any Chromium-family browser). Run it before every upload — a fresh checkout has no PDFs, which is deliberate: a committed PDF goes stale silently when a source changes without a rebuild.

Conventions there are load-bearing, from Adobe's August 2026 marketing-review rejection of submission `fc2xb678ho`: document titles read **"Paystack Payments for Magento 2"** with the document type as subtitle, never Magento-first; no Adobe or Magento logos; and Long Description bullets must be re-entered using the Marketplace editor's own bullet button rather than pasted. See `marketplace/README.md`.

The guides are merchant-facing and intentionally diverge from `README.md` — they omit the Docker development environment and contribution sections. Changes to one do not automatically belong in the other.

## Development Environment

```bash
cd dev
cp .env.example .env
docker compose up -d
bash setup.sh
```

The `dev/` directory contains a full Docker-based Magento 2 environment (Magento 2.4.8 via the Mage-OS mirror — no Adobe Marketplace auth needed). `docker compose up -d` builds the image and installs Magento on first run (~8 min total); `setup.sh` enables the module, disables 2FA, sets developer mode, and seeds test data (`dev/seed-products.php`). Containers: `paystack-magento`, `paystack-db`, `paystack-search`.

- Storefront: `http://localhost:8080` · Admin: `http://localhost:8080/admin` (`admin` / `Admin12345!`)
- Paystack test card: `4084 0840 8408 4081`, exp `12/30`, CVV `408`, PIN `0000`, OTP `123456`
- `docker compose down -v` resets all data.

The local `dev/` env uses the Mage-OS **Community Edition** mirror. It **cannot** reproduce Adobe Commerce (Enterprise) issues — those depend on EE-only layers (Varnish FPC, Content Staging). For EE-specific reproduction there is a separate `dev-ee/` harness (see below).

### `dev-ee/` — Enterprise baseline harness

`dev-ee/` is a standalone EE + Varnish + Selenium + MFTF harness (`run-ee-baseline.sh`) built to determine whether two EE-only MFTF failures reported in Adobe's QA (`MC-84` AdminConfigurableProductCreateTest, `MC-26602` AdminCreateGroupedProductTest) are caused by this module or are pre-existing EE core-test flakiness. It runs each test N times in two arms (no-module vs with-module) and compares failure rates. It is the empirical counterpart to `docs/EE-NO-MODULE-BASELINE.md`.

**Status:** written without valid Adobe Commerce keys and **never executed end-to-end** — the local `auth.json` keys return HTTP 401, and `check-ee-keys.sh` preflight refuses to run until they work. Treat `run-ee-baseline.sh` as a runbook, not a one-shot; fragile spots are marked `SEAM:` with manual fallbacks in its README.

## Testing

Tests use the Magento Functional Testing Framework (MFTF), located in `Test/Mftf/`. MFTF tests run against a live Magento instance:

```bash
# From Magento root (not this repo root)
vendor/bin/mftf run:test PaystackPaymentConfigAvailableTest
vendor/bin/mftf run:test StorefrontPaystackCheckoutRendersTest
```

Current tests (`Test/Mftf/Test/`): `PaystackPaymentConfigAvailableTest.xml` and `StorefrontPaystackCheckoutRendersTest.xml`, backed by the page object `Test/Mftf/Page/PaystackPaymentConfigPage.xml`. `Test/Mftf/Suite/` exists but is **empty** — there are no suites, so `vendor/bin/mftf run:suite` has nothing to run.

### Unit tests

There are 400+ PHPUnit tests in `Test/Unit/`, and they are **not runnable from a fresh checkout** — the shipped `composer.json` has an empty `require` block and no `require-dev` on purpose. The test dependencies live in a CI-only manifest:

```bash
cd Test/Unit && composer install    # 184 packages, pinned by the committed lock
cd - && Test/Unit/vendor/bin/phpunit -c phpunit.xml --no-coverage
```

Do **not** move those deps into the root `composer.json`: the committed root `composer.lock` has a stale content-hash (it locks `yabacon/paystack-php`, a package absent from `require`), so `composer install` would refuse until regenerated — and the regenerated lock ships in the Marketplace zip. 3.0.10 passed Adobe review with an empty `require`; keep that surface untouched.

`phpunit.xml` at the repo root is the single config shared by CI and local runs. It bootstraps `Test/Unit/vendor/autoload.php` and excludes `Test/Unit/vendor` from discovery, because `magento/framework` ships its own `*Test.php` files that fatal when loaded. Its cache lives in `Test/Unit/.phpunit.cache` so it cannot leak into the package.

`dev/docker-compose.yml` masks `Test/Unit/vendor` with an anonymous volume — the repo is bind-mounted as a Magento module, and a second `magento/framework` inside it would be scanned by `setup:di:compile`. **`dev-repro/` needs the same line but is gitignored and untracked**, so that fix is local-only; anyone recreating `dev-repro/` must re-add it.

### Checkout script tests

`node --test Test/Unit/Js/*.test.js` runs the inline renderer's tests. No npm packages are needed.

There is no configured linter or static-analysis tooling (no PHPCS/PHPStan config, no composer `scripts`); match the surrounding code style by hand.

CI is `.github/workflows/phpunit.yml` (unit tests on PHP 8.5, and the checkout script tests) and `.github/workflows/codeql-analysis.yml` (CodeQL — note it scans **JavaScript only**, so the PHP money path gets no static analysis, and it still pins retired action/CodeQL v1 versions).

The `docs/` directory (gitignored, never shipped) holds local MFTF Allure report artifacts (`mftfmagento/`, `mftfvendor/`) plus the `EE-NO-MODULE-BASELINE.md` analysis — it is not module code.

## Architecture

### Payment Flows

There are two integration types, selectable in admin config:

**Inline (default)**: Paystack popup opens in the browser after order is placed.
1. JS calls `afterPlaceOrder()` → `POST /paystack/payment/initialize` creates the transaction on the server and returns `{outcome, access_code, reference, quote_id}` → the popup opens with the access code. No public key is involved
2. On success, JS (using the server's reference, because the popup gives none for some channels) calls `GET /V1/paystack/verify/{reference}_{quoteId}` (REST API, anonymous)
3. `PaymentManagement::verifyPayment()` verifies with Paystack API, calls `Model/PaymentSettlement::register()` (binds the reference, registers the payment, advances order state), then dispatches `paystack_payment_verify_after`
4. `ObserverAfterPaymentVerify` sends the confirmation email (email-only — see below)

**Standard (redirect)**: Customer is redirected to Paystack's hosted page.
1. `/paystack/payment/setup` — initializes transaction, redirects to Paystack
2. `/paystack/payment/callback` — Paystack returns here; verifies transaction, calls `Model/PaymentSettlement::register()`, dispatches `paystack_payment_verify_after`
3. `/paystack/payment/recreate` — retry path, opened only by the inline checkout script (a failed redirect payment ends on core's failure page instead): asks Paystack about the order's inline references first, then cancels the failed/abandoned order, restores the quote, and redirects back to the checkout payment step. An order that may still be paid, or could not be checked, is kept

**Webhook** (independent, server-to-server):
- `/paystack/payment/webhook` — receives `charge.success` events from Paystack
- Validates the signature (`Gateway/WebhookSignatureVerifier.php`): with a saved `whsec_` only `Paystack-Signature` counts; without one, `X-Paystack-Signature` counts only while the saved key is an `sk_`. Then verifies transaction, finds the order via `Model/WebhookOrderResolver` (increment id → reference already bound → `metadata.orderId`+`quoteId` → quote: lone order, else the single payable Paystack order), calls `Model/PaymentSettlement::register()`, dispatches `paystack_payment_verify_after`
- When Paystack refuses the store's key (401/403), the webhook answers 503 so Paystack retries
- A decided rejection of a real charge is acknowledged (200) only once its order-history comment is saved (`historyRecorded`); closed orders get `order_closed` (200 once recorded), held/payment-review orders `order_not_payable` (retried)
- CSRF validation skipped via `Plugin/CsrfValidatorSkip.php`

`Model/PaymentSettlement::register()` is the single class that binds the Paystack reference to an order, registers the captured payment (`total_paid`, invoice, transaction row via `registerCaptureNotification()`), and records rejection history — for all three verification paths above, before any of them dispatches `paystack_payment_verify_after`. Each consumer dispatches the settled order instance `register()` returns, not its own stale one. `ObserverAfterPaymentVerify.php` no longer advances order state at all: it is email-only now, gated on `!$order->getEmailSent()` (register() already saved the order by the time the observer runs). Initial order confirmation email is suppressed by `ObserverBeforeSalesOrderPlace` until payment is verified. Both observers must be registered in **every** DI area a checkout path can place/verify an order from — `Model/PaymentManagement.php` (the inline flow's default integration type) runs in `webapi_rest`, not `frontend`, so both `etc/frontend/events.xml` and `etc/webapi_rest/events.xml` register both events; registering only one observer in `webapi_rest` without the other caused either a missing post-payment confirmation (inline orders stuck unadvanced) or a duplicate confirmation email (placement email unsuppressed, post-payment email also sent).

### Key Classes

| Class | Responsibility |
|---|---|
| `Gateway/PaystackApiClient.php` | All Paystack API calls: initialize transaction, verify, look up, validate webhook signature. `isOrderInTestMode($order)` is the only right source of a settlement's test mode |
| `Gateway/HttpTransport.php` | The one curl wrapper; everything that talks to Paystack goes through it |
| `Gateway/RestrictedKey/PermissionChecker.php` | Finds out what an `rk_` may do by calling one read-only route per permission |
| `Gateway/RestrictedKey/KeyFormat.php` | The only place that knows key prefixes and shapes |
| `Model/Config/Backend/ApiKey.php`, `WebhookSecret.php` | Validate new keys and secrets on save; `Credential` leaves unchanged values alone |
| `Block/System/Config/Form/Field/KeyNotice.php`, `Observer/RecheckSavedKey.php` | Admin notices about saved keys, and the re-check on each save |
| `Controller/Payment/Initialize.php` | Starts an inline payment on the server; shares references and look-ups with `Recreate` through `AbstractInlinePayment` |
| `Model/PaymentManagement.php` | REST API endpoint for inline payment verification |
| `Model/WebhookOrderResolver.php` | Finds the order a verified webhook charge is for, including inline retries where several orders share a quote (#69) |
| `Model/PaymentSettlement.php` | Binds the Paystack reference to an order, registers the captured payment, and records rejection/overpayment history — shared by all three verification paths |
| `Model/Ui/ConfigProvider.php` | Injects integration type and URLs into checkout JS config; also a saved public key, deprecated, for third-party checkouts |
| `Controller/Payment/AbstractPaystackStandard.php` | Base controller with shared utilities (quote loading, message handling) |
| `etc/csp_whitelist.xml` | Whitelists Paystack domains in Magento's Content Security Policy (additive; the Magento-standard mechanism) |

### DI Configuration Scoping

This is critical — the payment method is intentionally unavailable in admin order creation:

- `etc/frontend/di.xml` — registers `ConfigProvider`, `PaymentManagementInterface` preference, CSRF-skip plugin (CSP is handled by `etc/csp_whitelist.xml`, not here)
- `etc/adminhtml/di.xml` — intentionally empty (prevents EE admin crash on order create)
- `etc/webapi_rest/di.xml` — `PaymentManagementInterface` preference for REST API calls
- `etc/di.xml` — root scope (minimal)

### Configuration Path

All settings live under `payment/pstk_paystack/` in Magento config. `*_secret_key` holds a restricted key (`rk_`) or an older `sk_`; `*_webhook_secret` holds the `whsec_`. Both are encrypted. Test mode toggles between the test and live values in `PaystackApiClient`. Never send a key to the browser, a log or an exception message.

### References and the Transaction Anchor

Inline references are calculated, not stored: `<increment id>-<16 hex>`, for attempts 1 to 3, so `Initialize` and `Recreate` can ask Paystack about every attempt without a table. The order payment's `paystack_inline_started` mark is saved before an access code leaves the server; an order without it was never offered for payment.

`quoteId` and `orderId` (entity id) are still sent as transaction metadata, set by the server. The webhook needs them to find the order, and older or third-party checkouts supply them from the browser, so `register()`'s checks remain the actual bound. One quote can carry several orders, because `Recreate` cancels the order and reuses the quote.
