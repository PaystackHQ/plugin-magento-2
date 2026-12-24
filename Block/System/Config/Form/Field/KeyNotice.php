<?php

namespace Pstk\Paystack\Block\System\Config\Form\Field;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Phrase;
use Magento\Store\Model\ScopeInterface;
use Pstk\Paystack\Gateway\RestrictedKey\KeyFormat;
use Pstk\Paystack\Model\Payment\Paystack;

/**
 * Lists what needs attention in the saved keys and signing secrets, without printing any part of them.
 */
class KeyNotice extends \Magento\Config\Block\System\Config\Form\Field
{
    private const PATH_PREFIX = 'payment/' . Paystack::CODE . '/';

    private const MODES = ['test' => 'Test', 'live' => 'Live'];

    private const LABELS = [
        'test_secret_key' => 'Test Restricted Key',
        'live_secret_key' => 'Live Restricted Key',
        'test_webhook_secret' => 'Test Webhook Signing Secret',
        'live_webhook_secret' => 'Live Webhook Signing Secret',
        'test_public_key' => 'Test Public Key',
        'live_public_key' => 'Live Public Key',
    ];

    // Most urgent first.
    private const RANK_EXPOSED = 1;
    private const RANK_MISSING_WEBHOOK_SECRET = 2;
    private const RANK_INVALID = 3;
    private const RANK_ACCOUNT = 4;
    private const RANK_SECRET_KEY = 5;
    private const RANK_PUBLIC_KEY = 6;

    /**
     * @param AbstractElement $element
     * @return string A table row, or '' when there is nothing to say
     */
    public function render(AbstractElement $element)
    {
        try {
            $html = '';
            foreach ($this->messages() as [$severity, $text]) {
                $html .= sprintf(
                    '<div class="message message-%1$s %1$s" role="%2$s">%3$s</div>',
                    $severity,
                    $severity === 'error' ? 'alert' : 'status',
                    $this->escapeHtml((string) $text)
                );
            }

            return $html === '' ? '' : '<tr id="row_' . $element->getHtmlId() . '"><td colspan="4">'
                . '<div class="messages">' . $html . '</div></td></tr>';
        } catch (\Throwable $e) {
            // A notice must not take the payment settings page down. No message or trace: either can hold a key.
            $this->_logger->error(sprintf(
                'Paystack settings notice failed: %s at %s:%d',
                get_class($e),
                basename($e->getFile()),
                $e->getLine()
            ));

            return '';
        }
    }

    /**
     * @return array<int, array{0: string, 1: Phrase}> Severity and text
     */
    private function messages(): array
    {
        // The fields are not shown per store view.
        if ((string) $this->getRequest()->getParam('store') !== '') {
            return [];
        }

        $places = $this->places();
        $values = [];
        $found = [];
        foreach ($places as $index => $place) {
            $values[$index] = $this->read($place['code']);
            $found[$index] = $this->problems($values[$index]);
        }
        $found[0]['unreadable'] = $this->unreadable($values[0]);
        $editingDefault = $places[0]['code'] === null;
        $defaultValues = $editingDefault ? $values[0] : $this->read(null);
        $found = $this->dropHarmlessMissingSecrets($found, $editingDefault);

        $ranked = [self::RANK_ACCOUNT => $this->accountMessages($places, $values, $defaultValues)];
        foreach ($places as $index => $place) {
            $own = $found[$index];
            // What a website shares with the default is already reported there.
            if ($index > 0) {
                foreach ($own as $kind => $entries) {
                    $own[$kind] = array_diff_assoc($entries, $found[0][$kind]);
                }
            }
            foreach ($this->placeMessages($own, $place['code'], $defaultValues) as [$rank, $severity, $text]) {
                $ranked[$rank][] = [$severity, $index === 0 ? $text : __('Website "%1": %2', $place['website'], $text)];
            }
        }
        ksort($ranked);

        return array_merge(...array_values($ranked));
    }

    /**
     * @param array $found          As returned by problems(), one per place
     * @param bool  $editingDefault
     * @return array
     */
    private function dropHarmlessMissingSecrets(
        #[\SensitiveParameter]
        array $found,
        bool $editingDefault
    ): array {
        // An unreadable secret is not a missing one, and saving it again could erase what is stored.
        foreach (array_keys(self::MODES) as $mode) {
            if (isset($found[0]['unreadable'][$mode . '_webhook_secret'])) {
                foreach (array_keys($found) as $index) {
                    unset($found[$index]['missingWebhookSecret'][$mode]);
                }
            }
        }

        if ($editingDefault) {
            // Where every website has a secret of its own, the default's missing one refuses nothing.
            $websitesWithout = [];
            foreach (array_slice($found, 1) as $websiteFound) {
                $websitesWithout += $websiteFound['missingWebhookSecret'];
            }
            $found[0]['missingWebhookSecret'] = array_intersect_key(
                $found[0]['missingWebhookSecret'],
                $websitesWithout
            );
        }

        return $found;
    }

    /**
     * The edited scope first, then the websites below it. Store view values cannot be edited here, and reading each
     * would load its whole configuration.
     *
     * @return array<int, array{code: string|null, website: string|null}> code is null for the default scope
     */
    private function places(): array
    {
        $websiteParam = (string) $this->getRequest()->getParam('website');
        if ($websiteParam !== '') {
            $website = $this->_storeManager->getWebsite($websiteParam);

            return [['code' => $website->getCode(), 'website' => $website->getName()]];
        }

        $places = [['code' => null, 'website' => null]];
        foreach ($this->_storeManager->getWebsites() as $website) {
            $places[] = ['code' => $website->getCode(), 'website' => $website->getName()];
        }

        return $places;
    }

    /**
     * @param string|null $websiteCode Null for the default scope
     * @return array<string, string> Each field's effective value, and 'mode'
     */
    private function read(?string $websiteCode): array
    {
        $scope = $websiteCode === null ? ScopeConfigInterface::SCOPE_TYPE_DEFAULT : ScopeInterface::SCOPE_WEBSITES;
        $get = function (string $field) use ($scope, $websiteCode): string {
            return (string) $this->_scopeConfig->getValue(self::PATH_PREFIX . $field, $scope, $websiteCode);
        };

        $values = ['mode' => $get('test_mode') ? 'test' : 'live'];
        foreach (array_keys(self::LABELS) as $field) {
            $values[$field] = $get($field);
        }

        return $values;
    }

    /**
     * @param array $values As returned by read()
     * @return array<string, array<string, string>> For each kind of problem, field or mode to the value at fault
     */
    private function problems(
        #[\SensitiveParameter]
        array $values
    ): array {
        $problems = [
            'exposed' => [],
            'missingWebhookSecret' => [],
            'invalid' => [],
            'unreadable' => [],
            'secretKey' => [],
            'publicKey' => [],
        ];

        foreach (array_keys(self::MODES) as $mode) {
            $publicKey = trim($values[$mode . '_public_key']);
            if (KeyFormat::containsSecret($publicKey)) {
                $problems['exposed'][$mode] = $publicKey;
            } elseif ($publicKey !== '') {
                $problems['publicKey'][$mode] = $publicKey;
            }

            $field = $mode . '_secret_key';
            $key = $values[$field];
            $isSecretKey = KeyFormat::isSecretKey($key);
            if ($key !== ''
                && (KeyFormat::mode($key) !== $mode || !($isSecretKey || KeyFormat::isRestrictedKey($key)))
            ) {
                $problems['invalid'][$field] = $key;
            } elseif ($isSecretKey) {
                $problems['secretKey'][$field] = $key;
            }

            $field = $mode . '_webhook_secret';
            if ($values[$field] !== '' && !KeyFormat::isWebhookSecret($values[$field])) {
                $problems['invalid'][$field] = $values[$field];
            }
        }

        $mode = $values['mode'];
        $key = $values[$mode . '_secret_key'];
        if (KeyFormat::hasRestrictedPrefix($key) && $values[$mode . '_webhook_secret'] === '') {
            // The key, so that a website using the default's key is not reported again.
            $problems['missingWebhookSecret'][$mode] = $key;
        }

        return $problems;
    }

    /**
     * Fields of the edited scope with a stored value that reads as empty, as after a change of encryption key.
     *
     * @param array $values As returned by read() for the edited scope
     * @return array<string, string>
     */
    private function unreadable(
        #[\SensitiveParameter]
        array $values
    ): array {
        // The config form hands its renderers the rows saved at the edited scope.
        $stored = (array) $this->getConfigData();
        $unreadable = [];
        foreach (array_keys(self::LABELS) as $field) {
            if ($values[$field] === '' && (string) ($stored[self::PATH_PREFIX . $field] ?? '') !== '') {
                $unreadable[$field] = '';
            }
        }

        return $unreadable;
    }

    /**
     * @param array       $problemValues As returned by problems(), without what the default scope reports
     * @param string|null $websiteCode   Null for the default scope
     * @param array       $defaultValues As returned by read() for the default scope
     * @return array<int, array{0: int, 1: string, 2: Phrase}> Rank, severity and text
     */
    private function placeMessages(
        #[\SensitiveParameter]
        array $problemValues,
        ?string $websiteCode,
        #[\SensitiveParameter]
        array $defaultValues
    ): array {
        $messages = [];

        foreach ($problemValues['exposed'] as $mode => $publicKey) {
            $field = $mode . '_public_key';
            $sameAsDefault = $publicKey === trim($defaultValues[$field]);
            $text = __(
                'The %1 field holds a secret key or signing secret. This field is not protected, so treat the value '
                . 'as exposed. If the store also uses it as its key or signing secret, save a replacement first, then '
                . 'revoke it in your Paystack Dashboard and clear this field by running: %2 If it is set in app/etc '
                . 'or by an environment variable, remove it there instead.',
                __(self::LABELS[$field]),
                $this->clearCommand($field, $websiteCode, $sameAsDefault)
            );
            $messages[] = [self::RANK_EXPOSED, 'error', $this->withReach($text, $websiteCode, $sameAsDefault)];
        }

        foreach (array_keys($problemValues['missingWebhookSecret']) as $mode) {
            $messages[] = [self::RANK_MISSING_WEBHOOK_SECRET, 'error', __(
                '%1 mode is on with a restricted key, but no %2 is saved. Webhooks from Paystack are refused, so an '
                . 'order stays unpaid if the customer does not return to the store after paying. Copy the secret from '
                . 'your Paystack Dashboard: Developers > API configuration > Webhook signing secret.',
                __(self::MODES[$mode]),
                __(self::LABELS[$mode . '_webhook_secret'])
            )];
        }

        if ($problemValues['invalid']) {
            $messages[] = [self::RANK_INVALID, 'error', __(
                'Not valid for the field it is saved in: %1. Key fields take a restricted key (rk_) and signing '
                . 'secret fields take a signing secret (whsec_), each for the matching test or live mode. Copy the '
                . 'full, unmasked value from your Paystack Dashboard and save it again.',
                $this->labels($problemValues['invalid'])
            )];
        }

        if ($problemValues['unreadable']) {
            $messages[] = [self::RANK_INVALID, 'error', __(
                'Saved but cannot be read: %1. If the encryption key of your store has changed, restore it before '
                . 'saving any payment setting, or what is stored may be erased. An empty value in app/etc/env.php or '
                . 'an environment variable can also cause this.',
                $this->labels($problemValues['unreadable'])
            )];
        }

        if ($problemValues['secretKey']) {
            $messages[] = [self::RANK_SECRET_KEY, 'notice', __(
                'A secret key (sk_) is saved in: %1. It still works, but we recommend a restricted key (rk_) with only '
                . 'Transactions read and Transactions write, saved together with the webhook signing secret.',
                $this->labels($problemValues['secretKey'])
            )];
        }

        foreach ($problemValues['publicKey'] as $mode => $publicKey) {
            $field = $mode . '_public_key';
            $sameAsDefault = $publicKey === trim($defaultValues[$field]);
            $text = __(
                'A public key is still saved in the %1 field. The module\'s own checkout no longer needs it. If your '
                . 'theme or another extension replaces the Paystack checkout, keep it. To clear it, run: %2 If it is '
                . 'set in app/etc or by an environment variable, remove it there instead.',
                __(self::LABELS[$field]),
                $this->clearCommand($field, $websiteCode, $sameAsDefault)
            );
            $messages[] = [self::RANK_PUBLIC_KEY, 'notice', $this->withReach($text, $websiteCode, $sameAsDefault)];
        }

        return $messages;
    }

    /**
     * Says so when the command on a website's page clears a value the other websites share.
     *
     * @param Phrase      $text
     * @param string|null $websiteCode Null for the default scope
     * @param bool        $sameAsDefault
     * @return Phrase
     */
    private function withReach(Phrase $text, ?string $websiteCode, bool $sameAsDefault): Phrase
    {
        return $websiteCode !== null && $sameAsDefault
            ? __('%1 This value is saved for all websites, so clearing it affects every one of them.', $text)
            : $text;
    }

    /**
     * Websites that set only one of the key and the signing secret, which may then be from two accounts.
     *
     * @param array $places  As returned by places()
     * @param array $values  As returned by read(), one per place
     * @param array $defaultValues As returned by read() for the default scope
     * @return array<int, array{0: string, 1: Phrase}> Severity and text
     */
    private function accountMessages(
        array $places,
        #[\SensitiveParameter]
        array $values,
        #[\SensitiveParameter]
        array $defaultValues
    ): array {
        $websites = [];
        foreach ($places as $index => $place) {
            if ($place['code'] === null) {
                continue;
            }
            $mode = $values[$index]['mode'];
            $key = $values[$index][$mode . '_secret_key'];
            $secret = $values[$index][$mode . '_webhook_secret'];
            $ownKey = $key !== $defaultValues[$mode . '_secret_key'];
            $ownSecret = $secret !== $defaultValues[$mode . '_webhook_secret'];
            if ($key !== '' && $secret !== '' && $ownKey !== $ownSecret) {
                $websites[$ownKey ? 'key' : 'secret'][$mode][] = '"' . $place['website'] . '"';
            }
        }

        $editingWebsite = $places[0]['code'] !== null;
        $advice = __('Check that both belong to the same Paystack account, or webhooks may be refused.');
        $messages = [];
        foreach ($websites as $own => $modes) {
            foreach ($modes as $mode => $names) {
                if ($editingWebsite) {
                    $text = $own === 'key'
                        ? __('This website has its own %1 mode key but uses the default webhook signing secret.', $mode)
                        : __(
                            'This website has its own %1 mode webhook signing secret but uses the default key.',
                            $mode
                        );
                } else {
                    $text = $own === 'key'
                        ? __(
                            'These websites have their own %1 mode key but use the default webhook signing secret: %2.',
                            $mode,
                            implode(', ', $names)
                        )
                        : __(
                            'These websites have their own %1 mode webhook signing secret but use the default key: %2.',
                            $mode,
                            implode(', ', $names)
                        );
                }
                $messages[] = ['warning', __('%1 %2', $text, $advice)];
            }
        }

        return $messages;
    }

    /**
     * @param array $fieldValues Keyed by field name
     * @return string
     */
    private function labels(
        #[\SensitiveParameter]
        array $fieldValues
    ): string {
        $labels = [];
        foreach (array_keys($fieldValues) as $field) {
            $labels[] = (string) __(self::LABELS[$field]);
        }

        return implode(', ', $labels);
    }

    /**
     * @param string      $field
     * @param string|null $websiteCode Null for the default scope
     * @param bool        $sameAsDefault
     * @return string
     */
    private function clearCommand(string $field, ?string $websiteCode, bool $sameAsDefault): string
    {
        // A website showing the default's value has to be cleared at the default, or the value stays saved there.
        $scope = $websiteCode === null || $sameAsDefault
            ? ''
            : '--scope=' . ScopeInterface::SCOPE_WEBSITES . ' --scope-code=' . $websiteCode . ' ';

        return 'bin/magento config:set ' . $scope . self::PATH_PREFIX . $field . " ''";
    }
}
