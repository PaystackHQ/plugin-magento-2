<?php

namespace Pstk\Paystack\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Phrase;
use Magento\Framework\Registry;
use Pstk\Paystack\Gateway\RestrictedKey\KeyFormat;
use Pstk\Paystack\Gateway\RestrictedKey\PermissionChecker;

/**
 * Accepts only a new restricted key, of the field's mode, with the required permissions and none of the
 * sensitive ones checked.
 */
class ApiKey extends Credential
{
    /** @var PermissionChecker */
    private $permissionChecker;

    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        EncryptorInterface $encryptor,
        PermissionChecker $permissionChecker,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->permissionChecker = $permissionChecker;
        parent::__construct(
            $context,
            $registry,
            $config,
            $cacheTypeList,
            $encryptor,
            $resource,
            $resourceCollection,
            $data
        );
    }

    /**
     * @param string $value
     * @return Phrase|null
     */
    protected function validateNew(
        #[\SensitiveParameter]
        string $value
    ): ?Phrase {
        $mode = $this->fieldMode();
        $reason = $this->refusalReason($value, $mode);
        if ($reason === null) {
            return null;
        }

        return $mode === 'live' ? __('Live key: %1', $reason) : __('Test key: %1', $reason);
    }

    /**
     * @param string $value
     * @param string $mode 'test' or 'live'
     * @return Phrase|null
     */
    private function refusalReason(
        #[\SensitiveParameter]
        string $value,
        string $mode
    ): ?Phrase {
        if (KeyFormat::isSecretKey($value)) {
            return __(
                'Secret keys (sk_) can no longer be saved. Create a restricted key (rk_%1_) in your Paystack '
                . 'Dashboard: Developers > API configuration > Restricted API keys. Give it only Transactions read '
                . 'and Transactions write.',
                $mode
            );
        }

        if (KeyFormat::isPublicKey($value)) {
            return __('This is a public key. This field takes a restricted key, which starts with rk_%1_.', $mode);
        }

        $keyMode = KeyFormat::mode($value);
        if ($keyMode !== null && $keyMode !== $mode) {
            return __(
                'This is a %1 mode key, but this field takes a %2 mode restricted key, which starts with rk_%2_.',
                $keyMode,
                $mode
            );
        }

        if (!KeyFormat::isRestrictedKey($value)) {
            return __(
                'This is not a Paystack restricted key. The key for this field starts with rk_%1_. Copy the full, '
                . 'unmasked key from your Paystack Dashboard: Developers > API configuration > Restricted API keys.',
                $mode
            );
        }

        return $this->verdictRefusal($this->checkPermissions($value, $mode));
    }

    /**
     * @param string $value
     * @param string $mode 'test' or 'live'
     * @return array As returned by PermissionChecker::check(), also logged
     */
    private function checkPermissions(
        #[\SensitiveParameter]
        string $value,
        string $mode
    ): array {
        // The generated proxy can fail while building the checker, outside the checker's own guard.
        try {
            $verdict = $this->permissionChecker->check($value);
        } catch (\Throwable $e) {
            $verdict = [
                'code' => PermissionChecker::UNVERIFIABLE,
                'reason' => PermissionChecker::REASON_ERROR,
                // Never the message or trace, either of which can hold the key.
                'detail' => sprintf('%s at %s:%d', get_class($e), basename($e->getFile()), $e->getLine()),
            ];
        }
        $line = rtrim(sprintf(
            'Paystack restricted key check (%s): %s %s %s',
            $mode,
            $verdict['code'] ?? 'none',
            $verdict['probes'] ?? '',
            $verdict['detail'] ?? ''
        ));
        if (($verdict['reason'] ?? null) === PermissionChecker::REASON_ERROR) {
            $this->_logger->error($line);
        } else {
            $this->_logger->info($line);
        }

        return $verdict;
    }

    /**
     * @param array $verdict As returned by PermissionChecker::check()
     * @return Phrase|null Null only for an explicit ok
     */
    private function verdictRefusal(array $verdict): ?Phrase
    {
        switch ($verdict['code'] ?? null) {
            case PermissionChecker::OK:
                return null;
            case PermissionChecker::INVALID_KEY:
                return __(
                    'Paystack did not accept this key. Check that you copied the full, unmasked key. It may also '
                    . 'have expired, or restricted keys may not be enabled on your Paystack account yet.'
                );
            case PermissionChecker::MISSING_SCOPE:
                if ($verdict['refused']) {
                    return __(
                        'This restricted key is missing a permission the store needs: %1. It also has permissions '
                        . 'it must not have: %2. Add the first and remove the second in your Paystack Dashboard, '
                        . 'then enter the key here again and save.',
                        implode(', ', $verdict['missing']),
                        implode(', ', $verdict['refused'])
                    );
                }

                return __(
                    'This restricted key is missing a permission the store needs: %1. Add it in your Paystack '
                    . 'Dashboard, then enter the key here again and save.',
                    implode(', ', $verdict['missing'])
                );
            case PermissionChecker::SENSITIVE_SCOPE:
                return __(
                    'This restricted key has permissions it must not have: %1. Remove them in your Paystack '
                    . 'Dashboard, then enter the key here again and save. Give the key only Transactions read and '
                    . 'Transactions write.',
                    implode(', ', $verdict['refused'])
                );
            default:
                return $this->unverifiableReason($verdict);
        }
    }

    /**
     * @param array $verdict As returned by PermissionChecker::check()
     * @return Phrase
     */
    private function unverifiableReason(array $verdict): Phrase
    {
        switch ($verdict['reason'] ?? null) {
            case PermissionChecker::REASON_SLOW:
                return __(
                    'Paystack did not answer in time, so this key could not be checked. Try again. If it keeps '
                    . 'happening, check that this server can reach api.paystack.co, or contact Paystack Support.'
                );
            case PermissionChecker::REASON_UNREACHABLE:
                return __(
                    'Paystack could not be reached, so this key could not be checked. Try again. If it keeps '
                    . 'happening, check that this server can reach api.paystack.co, or contact Paystack Support.'
                );
            case PermissionChecker::REASON_ERROR:
                return __(
                    'This key could not be checked because of an error on this server. See var/log/system.log.'
                );
            case PermissionChecker::REASON_BLOCKED:
                $unchecked = $verdict['unchecked'] ?? null;
                if ($unchecked !== null) {
                    return __(
                        'Paystack gave an unexpected answer when checking the %1 permission. If this key has that '
                        . 'permission, remove it. If it does not, contact Paystack Support.',
                        $unchecked
                    );
                }
        }

        return __(
            'Paystack gave an unexpected answer, so this key could not be checked. Try again in a few minutes. If it '
            . 'keeps happening, contact Paystack Support.'
        );
    }
}
