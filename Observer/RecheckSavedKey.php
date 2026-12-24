<?php

namespace Pstk\Paystack\Observer;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Phrase;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Pstk\Paystack\Gateway\RestrictedKey\KeyFormat;
use Pstk\Paystack\Gateway\RestrictedKey\PermissionChecker;
use Pstk\Paystack\Model\Payment\Paystack;

/**
 * Warns when the saved restricted key of the active mode no longer passes the permission check. Runs after the
 * settings are saved and never fails the save.
 */
class RecheckSavedKey implements ObserverInterface
{
    private const PATH_PREFIX = 'payment/' . Paystack::CODE . '/';

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    /** @var PermissionChecker */
    private $permissionChecker;

    /** @var ManagerInterface */
    private $messageManager;

    /** @var LoggerInterface */
    private $logger;

    /** @var StoreManagerInterface */
    private $storeManager;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        PermissionChecker $permissionChecker,
        ManagerInterface $messageManager,
        LoggerInterface $logger,
        StoreManagerInterface $storeManager
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->permissionChecker = $permissionChecker;
        $this->messageManager = $messageManager;
        $this->logger = $logger;
        $this->storeManager = $storeManager;
    }

    public function execute(Observer $observer)
    {
        try {
            $this->recheck((array) $observer->getEvent()->getData('configData'));
        } catch (\Throwable $e) {
            // No message or trace: either can hold a key.
            $this->logger->error(sprintf(
                'Paystack saved key re-check failed: %s at %s:%d',
                get_class($e),
                basename($e->getFile()),
                $e->getLine()
            ));
        }
    }

    /**
     * @param array $postedValues What the admin form posted: section, website, store and groups
     * @return void
     */
    private function recheck(
        #[\SensitiveParameter]
        array $postedValues
    ): void {
        // The key fields are not shown per store view, so a save there cannot have changed them.
        if (($postedValues['section'] ?? null) !== 'payment'
            || !isset($postedValues['groups'][Paystack::CODE])
            || (string) ($postedValues['store'] ?? '') !== ''
        ) {
            return;
        }

        $website = (string) ($postedValues['website'] ?? '');
        $scope = $website === '' ? ScopeConfigInterface::SCOPE_TYPE_DEFAULT : ScopeInterface::SCOPE_WEBSITES;
        $scopeCode = $website === '' ? null : $website;
        if (!$this->isActive($scope, $scopeCode)) {
            return;
        }

        $mode = $this->scopeConfig->getValue(self::PATH_PREFIX . 'test_mode', $scope, $scopeCode) ? 'test' : 'live';
        // A key checked earlier in this save is not probed again, as the checker remembers its verdict.
        $key = (string) $this->scopeConfig->getValue(self::PATH_PREFIX . $mode . '_secret_key', $scope, $scopeCode);
        if (!KeyFormat::isRestrictedKey($key)) {
            return;
        }

        $verdict = $this->permissionChecker->check($key);
        $line = rtrim(sprintf(
            'Paystack saved key re-check (%s): %s %s %s',
            $mode,
            $verdict['code'] ?? 'none',
            $verdict['probes'] ?? '',
            $verdict['detail'] ?? ''
        ));
        if (($verdict['reason'] ?? null) === PermissionChecker::REASON_ERROR) {
            $this->logger->error($line);
        } else {
            $this->logger->info($line);
        }

        $problem = $this->problem($verdict);
        if ($problem !== null) {
            $this->messageManager->addWarningMessage((string) ($mode === 'live'
                ? __('Your settings were saved, but check the live key. %1', $problem)
                : __('Your settings were saved, but check the test key. %1', $problem)));
        }
    }

    /**
     * The default's key also serves every website that inherits it, so one of them having the method on is enough.
     *
     * @param string      $scope
     * @param string|null $scopeCode
     * @return bool
     */
    private function isActive(string $scope, ?string $scopeCode): bool
    {
        if ($this->scopeConfig->getValue(self::PATH_PREFIX . 'active', $scope, $scopeCode)) {
            return true;
        }
        if ($scope !== ScopeConfigInterface::SCOPE_TYPE_DEFAULT) {
            return false;
        }
        foreach ($this->storeManager->getWebsites() as $website) {
            $code = $website->getCode();
            if ($this->scopeConfig->getValue(self::PATH_PREFIX . 'active', ScopeInterface::SCOPE_WEBSITES, $code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array $verdict As returned by PermissionChecker::check()
     * @return Phrase|null Null unless Paystack showed that something is wrong
     */
    private function problem(array $verdict): ?Phrase
    {
        switch ($verdict['code'] ?? null) {
            case PermissionChecker::INVALID_KEY:
                return __(
                    'Paystack did not accept the saved restricted key. It may have expired or been deleted, or '
                    . 'restricted keys may not be enabled on your Paystack account. Payments will fail until a working '
                    . 'key is saved.'
                );
            case PermissionChecker::MISSING_SCOPE:
                if ($verdict['refused']) {
                    return __(
                        'The saved restricted key is missing a permission the store needs: %1. It also has '
                        . 'permissions it must not have: %2. Add the first and remove the second in your Paystack '
                        . 'Dashboard.',
                        implode(', ', $verdict['missing']),
                        implode(', ', $verdict['refused'])
                    );
                }

                return __(
                    'The saved restricted key is missing a permission the store needs: %1. Add it in your Paystack '
                    . 'Dashboard.',
                    implode(', ', $verdict['missing'])
                );
            case PermissionChecker::SENSITIVE_SCOPE:
                return __(
                    'The saved restricted key has permissions it must not have: %1. Remove them in your Paystack '
                    . 'Dashboard. Give the key only Transactions read and Transactions write.',
                    implode(', ', $verdict['refused'])
                );
            default:
                return null;
        }
    }
}
