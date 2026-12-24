# Paystack Payments for Magento 2

User Guide

<!-- Version is injected from composer.json at build time. Never hardcode it here. -->

This guide covers configuring and operating the extension. For installation
instructions, see the Installation Guide. For configuration paths, routes and
event names, see the Reference Manual.

## Enable and Configure

In the Magento Admin, go to **Stores > Configuration > Sales > Payment Methods** and open the **Paystack** section.

- **Enabled** — set to *Yes* to offer Paystack at checkout. Off by default after installation.
- **Title** — the label customers see at checkout. Defaults to *Credit/Debit Cards (powered by Paystack)*.
- **Integration Type** — *Inline* or *Redirect*. See below.
- **Test Mode** — *Yes* uses your test keys and processes no real money. *No* uses your live keys.
- **Test Restricted Key** and **Test Webhook Signing Secret** — used when Test Mode is *Yes*.
- **Live Restricted Key** and **Live Webhook Signing Secret** — used when Test Mode is *No*.
- **Debug** — writes extra diagnostic detail to the Magento logs.
- **Sort Order** — position of Paystack among your other payment methods at checkout.
- **Payment from Applicable Countries** — restrict Paystack to specific billing countries.
- **Minimum Order Total** and **Maximum Order Total** — order totals outside this range will not see Paystack at checkout.

Click **Save Config**, then flush the cache if prompted.

Keys and signing secrets are stored encrypted by Magento and are never displayed again after saving. Leave the dots in place to keep the saved value.

## Create a Restricted Key

A restricted key can only do what you allow. If it ever leaks, it does far less harm than a secret key.

1. In your Paystack Dashboard, go to **Developers > API configuration > Restricted API keys**.
2. Create a key with only **Transactions read** and **Transactions write**.
3. Copy the full key. A test key starts with `rk_test_` and a live key with `rk_live_`.
4. Paste it into the field for the same mode and click **Save Config**.

Note the key's expiry date, and replace the key before then. When it expires, payments stop.

### What happens when you save

The extension checks a new key with Paystack before saving it. The key is refused if:

- it is a secret key, a public key, or a key for the other mode
- it lacks Transactions read or Transactions write
- it has any of these permissions: Disputes and refunds, Bulk charges, Direct debit, Preauthorizations, Settlements, Subaccounts, Transfers, Virtual accounts, Webhooks, Connect or Payouts
- Paystack cannot be reached to check it

When a key is refused, your saved key stays in place. Nothing else you entered in that save is kept, so enter it all again. The check can take up to 20 seconds per key. On a slow connection, save one key at a time.

Some permissions are not checked: Account, Balance, Banks, Customers, Customer insights, Payment pages, Payment requests, Plans, Products, Terminals and Verification. The store does not need them, so leave them off.

### If you still use a secret key

A secret key (`sk_`) saved by an earlier version keeps working. Once you replace it, clear it or set it to *Use Default*, you cannot enter it again. The Installation Guide lists the steps for moving to a restricted key.

## Choose an Integration Type

**Inline** opens the Paystack payment window over your store. The customer enters their details and completes payment without leaving your site, then returns straight to the order success page. This is the default and suits most stores.

**Redirect** sends the customer to a Paystack-hosted payment page and returns them to your store when payment finishes. Choose this if your theme or a third-party checkout extension interferes with the inline window.

Paystack works with popular one-step checkout extensions. If you use one and the inline window does not open within it, switch to Redirect.

Both are fully PCI-compliant. Card details are never entered on, or stored by, your store — they are captured by Paystack directly.

If a customer closes the inline window without paying, the order is cancelled and their cart is restored. If the payment may still go through, such as a bank transfer or a payment waiting for approval in a banking app, the order is kept and the customer still gets their cart back.

If a redirect payment does not succeed, the customer returns to a page that says why. The order stays in **Pending** and the cart is not restored, so they need to place a new order to try again.

## Test Before Going Live

Leave **Test Mode** set to *Yes* and enter your test restricted key and signing secret. Place an order using Paystack's test card details, published in the [Paystack test-payments documentation](https://paystack.com/docs/payments/test-payments/). No money moves, and the order behaves exactly as it will in production.

Check that the order reaches **Processing** and that the confirmation email is sent.

When you are ready to accept real payments, set **Test Mode** to *No*, enter your live restricted key and signing secret, save, and place one small live order to confirm the end-to-end flow.

## Set Up Webhooks

A webhook lets Paystack notify your store directly when a payment succeeds, so orders are confirmed even if the customer closes their browser before returning. This matters most with the Redirect integration type.

1. In your Paystack Dashboard, go to **Developers > Webhooks**. On the older Dashboard, this is **Settings > API Keys & Webhooks**.
2. Set the Webhook URL to `https://yourdomain.com/paystack/payment/webhook`.
3. Save.
4. Go to **Developers > API configuration > Webhook signing secret** and copy the secret for the mode you use. It starts with `whsec_`.
5. Paste it into the matching **Webhook Signing Secret** field in Magento and click **Save Config**.
6. Send a test event from your Paystack Dashboard, or make a test payment, and check that Paystack shows the webhook as delivered.

The signing secret proves that a webhook really came from Paystack. A store that uses a restricted key refuses every webhook until the secret is saved. Once it is saved, only webhooks signed with it are accepted.

If you run several websites with different Paystack accounts, set the key **and** the signing secret for each website. Both must come from the same account. Each website shows its own webhook URL when you select it in the scope menu.

Your webhook URL is also shown in the Magento Admin at the top of the Paystack configuration section.

The URL must be reachable over HTTPS from the public internet. Webhooks cannot reach a store running on `localhost` or behind a private network.

## What Customers See

Paystack appears at the checkout payment step using the **Title** you configured, positioned according to **Sort Order**. Customers can pay by card, bank account, USSD, mobile money, or QR, depending on which channels are enabled on your Paystack account.

Paystack is offered on the storefront only. It is intentionally unavailable when creating orders from the Magento Admin, because those orders are placed without a customer present to authorise a payment.

## How Orders Progress

1. The customer places the order. It is created in **Pending** status and no confirmation email is sent yet.
2. The customer completes payment with Paystack.
3. The extension verifies the payment directly with Paystack — it never trusts the browser's word that payment succeeded.
4. On successful verification the order moves to **Processing** and the order confirmation email is sent.

Holding the confirmation email until payment is verified means customers are never emailed about an order that was not paid for.

If verification does not complete — the customer closed the browser, or the network dropped — the webhook confirms the payment independently and moves the order forward.

## Refunds

A verified order shows its payment on the order (paid amount, invoice, transaction reference), but Magento's own **Credit Memo** / refund action is not available for Paystack orders — the extension does not submit refunds back through Magento.

To refund a customer, issue the refund directly from your Paystack dashboard (or via Paystack's API). The Magento order itself is not updated automatically when you do this; add an order comment noting the refund if you want it visible on the order in Magento.

## Notices in the Paystack Settings

The top of the Paystack section warns you about problems with what is saved, for the default settings and for each website:

- **No signing secret is saved** — webhooks are being refused. Save the secret for the active mode.
- **Not valid** — the value is not the right kind for its field. Enter the right one.
- **Saved but cannot be read** — do not save any payment setting yet. See *Saved keys cannot be read* under Troubleshooting.
- **A secret key is saved** — it still works, but we recommend a restricted key.
- **A public key is still saved** — the extension's own checkout no longer needs it. Keep it only if your theme or another extension replaces the Paystack checkout.

Each time you save the payment settings, the restricted key in use is also checked again. You see a warning if Paystack no longer accepts it or its permissions have changed.

## Troubleshooting

**Paystack does not appear at checkout.** Confirm **Enabled** is *Yes*, that a restricted key is saved for the current mode, and that the order total falls between your configured minimum and maximum. Then run `php bin/magento cache:flush`.

**Orders stay in Pending after a successful payment.** Check that the webhook URL is set correctly in your Paystack dashboard and is reachable over HTTPS from the public internet. If Paystack shows the webhook as refused with `401`, the signing secret is missing, wrong, or from another account or mode. Also check that your server's clock is right: webhooks more than 5 minutes off are refused, so keep time synchronisation (NTP) on.

**Payments cannot be started.** The reason is in `var/log/system.log`. Look for lines that mention Paystack. The usual causes are a key that expired or was deleted, a missing permission, or an order currency your Paystack account does not accept.

**A key was refused although it looks right.** Copy the full key, not the masked one shown in the Dashboard. If it is still refused, restricted keys may not be available on your Paystack account yet. Contact Paystack.

**Saved keys cannot be read.** This happens when Magento's encryption key changed, for example after moving the store to another server. Restore the encryption key first, and do not save any payment setting before that: saving would replace the unreadable values with empty ones.

**An order's history says "a payment for this order may still be going through, so the order was not cancelled".** The customer closed the payment window while the payment could still complete, or while Paystack could not be reached. If it completes, the webhook updates the order. If the order stays in Pending, look for the payment in your Paystack dashboard, and cancel the order if there is none.

**A customer paid a Scan to Pay code after closing the window.** The store cannot tell that a code was shown, so it cancels the order when the window closes. The late payment is noted on the cancelled order. Refund it from the Paystack dashboard, or contact the customer.

**Payments succeed but no order appears.** Confirm the keys in Magento belong to the same Paystack business that processed the payment, and that **Test Mode** matches the mode the payment was made in. Each website's orders are checked against that website's own Test Mode setting.

**The inline window does not open.** Switch **Integration Type** to *Redirect* to confirm the rest of the flow works. If Redirect succeeds, a theme or checkout extension is likely blocking the inline window.

**Customers report being charged without an order.** Verify the payment reference in your Paystack dashboard, then check the webhook delivery log there. Paystack retries failed webhook deliveries.

**An order's history says "payment received after this order was closed".** Paystack took a payment for an order that was already cancelled, closed, completed or fully paid — for example a bank transfer that settled after the customer closed the payment window and checked out again. Search your orders for the reference in the comment. If the payment is not already reflected on an order, refund it from the Paystack dashboard or contact the customer.

## Support

For issues with this extension, use the [issue tracker](https://github.com/PaystackHQ/plugin-magento-2/issues).

For questions about your Paystack account, send a message from [our website](https://paystack.com/contact).
