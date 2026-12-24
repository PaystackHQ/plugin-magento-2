# Paystack Payments for Magento 2

Installation Guide

<!-- Version is injected from composer.json at build time. Never hardcode it here. -->

## Requirements

- Magento Open Source or Adobe Commerce 2.4.x
- PHP 8.2 or later
- A [Paystack account](https://dashboard.paystack.com/#/signup)
- Command-line access to your Magento installation

## Before You Begin

In your Paystack Dashboard, go to **Developers > API configuration** and prepare:

- a **restricted key**, with the permissions listed in the User Guide
- your **webhook signing secret**

Test mode and live mode each have their own. You can install the extension with either. A public key is not needed.

Take a backup of your Magento installation and database before installing on a production store.

## Install with Composer

This is the recommended method. From your Magento root folder:

```
composer require pstk/paystack-magento2-module
php bin/magento module:enable Pstk_Paystack
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento cache:flush
```

If your store runs in production mode, redeploy static content afterwards:

```
php bin/magento setup:static-content:deploy -f
```

## Install Manually

Use this method if you downloaded the extension package rather than installing from a repository.

1. Extract the package into `app/code/Pstk/Paystack/` in your Magento installation. The folder should contain `registration.php` at its top level.
2. From your Magento root folder, run:

```
php bin/magento module:enable Pstk_Paystack
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento cache:flush
```

In production mode, redeploy static content as shown above.

## Verify the Installation

Confirm the module is registered and enabled:

```
php bin/magento module:status Pstk_Paystack
```

The command should report the module as enabled. You can also check **Stores > Configuration > Sales > Payment Methods** in the Magento Admin, where a **Paystack** section should now appear.

The extension is installed but not yet active. It will not appear at checkout until you enable and configure it — see the User Guide.

## Upgrade

```
composer update pstk/paystack-magento2-module
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento cache:flush
```

For a manual installation, replace the contents of `app/code/Pstk/Paystack/` with the new version and run the same commands. Your configuration is stored in the Magento database and is preserved across upgrades.

In production mode, redeploy static content as shown above. Without it, the checkout keeps using the old payment script.

### Move from a Secret Key to a Restricted Key

If your store was set up with a secret key (`sk_`), it keeps working after the upgrade. We recommend moving to a restricted key, in this order:

1. Upgrade the extension.
2. Create a restricted key in your Paystack Dashboard.
3. Copy your webhook signing secret from the same place.
4. Save both in the Paystack settings. The User Guide describes the fields.
5. Make a test payment and check that the order reaches **Processing**.
6. Only then delete the old secret key in your Paystack Dashboard.

Before step 6, open the Paystack settings and check that they no longer say a secret key is saved. A test payment alone does not prove it, because payments also work with the old key. Check too that nothing else, such as another website or an accounting tool, still uses that secret key.

Earlier versions had a public key field. If you ever pasted a secret key into it, treat that key as exposed and replace it. The Paystack settings warn you about this, except for a value that was saved for a single store view. To check for those, look in `var/log/system.log` for "the public key field holds a secret" after a customer has opened the checkout.

### Go Back to an Earlier Version

Versions before restricted keys were supported cannot confirm webhooks with one. After going back, save a secret key in the Paystack settings again. This version does not accept new secret keys, so save it after the downgrade, not before.

## Uninstall

Disable the module and clear the generated code:

```
php bin/magento module:disable Pstk_Paystack
php bin/magento setup:upgrade
php bin/magento cache:flush
```

For a Composer installation, remove the package with `composer remove pstk/paystack-magento2-module`. For a manual installation, delete `app/code/Pstk/Paystack/`.

Disabling the module leaves its stored configuration in place, so re-enabling later restores your settings.

## Installation Troubleshooting

**The module does not appear in `module:status`.** Confirm the files are at `app/code/Pstk/Paystack/` and that `registration.php` sits at the top of that folder, then re-run `php bin/magento setup:upgrade`.

**`setup:di:compile` fails.** Remove the generated code and compile again:

```
rm -rf generated/code generated/metadata
php bin/magento setup:di:compile
```

**The Paystack section is missing from the Admin.** Flush the cache with `php bin/magento cache:flush`, then reload the configuration page. If you are running in production mode, redeploy static content.

**Changes do not take effect.** Magento caches configuration aggressively. Run `php bin/magento cache:flush` after any change made outside the Admin.

## Next Steps

With installation complete, see the **User Guide** to enable the extension, add your restricted key and webhook signing secret, choose an integration type, and set up webhooks.

## Support

For issues with this extension, use the [issue tracker](https://github.com/PaystackHQ/plugin-magento-2/issues).

For questions about your Paystack account, send a message from [our website](https://paystack.com/contact).
