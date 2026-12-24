<?php
namespace Pstk\Paystack\Model\Ui;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Store\Model\StoreManagerInterface;
use Pstk\Paystack\Gateway\RestrictedKey\KeyFormat;
use Psr\Log\LoggerInterface;

class ConfigProvider implements ConfigProviderInterface
{

    protected $paymentHelper;
    protected $storeManager;
    protected $logger;
    private $method;

    public function __construct(
        PaymentHelper $paymentHelper,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger
    ) {
        $this->paymentHelper = $paymentHelper;
        $this->storeManager = $storeManager;
        $this->logger = $logger;
    }

    /**
     * @return \Magento\Payment\Model\MethodInterface
     */
    private function getMethod()
    {
        if ($this->method === null) {
            $this->method = $this->paymentHelper->getMethodInstance(\Pstk\Paystack\Model\Payment\Paystack::CODE);
        }
        return $this->method;
    }

    /**
     * Retrieve assoc array of checkout configuration
     *
     * @return array
     */
    public function getConfig()
    {
        try {
            $method = $this->getMethod();

            $publicKey = $this->getPublicKey();
            $integrationType = $method->getConfigData('integration_type') ?: 'inline';
            $baseUrl = $this->storeManager->getStore()->getBaseUrl();

            $settings = [
                'integration_type' => $integrationType,
                'api_url' => $baseUrl . 'rest/',
                'integration_type_standard_url' => $baseUrl . 'paystack/payment/setup',
                'recreate_quote_url' => $baseUrl . 'paystack/payment/recreate',
            ];
            // Deprecated: the module's own checkout no longer reads it, third-party checkouts may.
            if ($publicKey !== '') {
                $settings['public_key'] = $publicKey;
            }

            return [
                'payment' => [
                    \Pstk\Paystack\Model\Payment\Paystack::CODE => $settings
                ]
            ];
        } catch (\Throwable $e) {
            $this->logger->error('Paystack ConfigProvider: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Get secret key for webhook process
     *
     * @return array
     */
    public function getSecretKeyArray()
    {
        $method = $this->getMethod();
        $data = ["live" => $method->getConfigData('live_secret_key')];
        if ($method->getConfigData('test_mode')) {
            $data = ["test" => $method->getConfigData('test_secret_key')];
        }

        return $data;
    }

    /**
     * @return string The saved public key, or '' when the field does not hold one
     */
    public function getPublicKey()
    {
        $method = $this->getMethod();
        $field = $method->getConfigData('test_mode') ? 'test_public_key' : 'live_public_key';
        $publicKey = trim((string) $method->getConfigData($field));

        if (KeyFormat::isPublicKeyShape($publicKey)) {
            return $publicKey;
        }

        if (KeyFormat::containsSecret($publicKey)) {
            $path = 'payment/' . \Pstk\Paystack\Model\Payment\Paystack::CODE . '/' . $field;
            $this->logger->warning(
                "Paystack: the public key field holds a secret, so treat it as exposed. If the store also uses it as "
                    . "its key or signing secret, save a replacement first, then revoke it in Paystack and clear the "
                    . "field with: bin/magento config:set $path '' (add --scope and --scope-code for a value saved "
                    . "per website or store view)"
            );
        }

        return '';
    }
}
