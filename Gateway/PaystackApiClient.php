<?php

namespace Pstk\Paystack\Gateway;

use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Sales\Api\Data\OrderInterface;
use Pstk\Paystack\Gateway\Exception\ApiException;
use Pstk\Paystack\Gateway\RestrictedKey\PermissionChecker;
use Pstk\Paystack\Model\Payment\Paystack as PaystackModel;

class PaystackApiClient
{
    /** Seconds */
    private const DEFAULT_TIMEOUT = 30;

    /** @var PaymentHelper */
    private $paymentHelper;

    /** @var string|null */
    private $secretKey;

    /** @var WebhookSignatureVerifier */
    private $signatureVerifier;

    /** @var HttpTransport */
    private $transport;

    public function __construct(
        PaymentHelper $paymentHelper,
        ?WebhookSignatureVerifier $signatureVerifier = null,
        ?HttpTransport $transport = null
    ) {
        $this->paymentHelper = $paymentHelper;
        $this->signatureVerifier = $signatureVerifier ?: new WebhookSignatureVerifier();
        $this->transport = $transport ?: new HttpTransport();
    }

    /**
     * @return string
     */
    private function getSecretKey(): string
    {
        if ($this->secretKey === null) {
            $this->secretKey = $this->getModeConfig('secret_key');
        }
        return $this->secretKey;
    }

    /**
     * @param string $suffix Config field name without its test_/live_ prefix
     * @return string
     */
    private function getModeConfig(string $suffix): string
    {
        $prefix = $this->isTestMode() ? 'test_' : 'live_';

        return (string) $this->paymentHelper
            ->getMethodInstance(PaystackModel::CODE)
            ->getConfigData($prefix . $suffix);
    }

    /**
     * The mode in use for the current store, which decides the keys: `getModeConfig()`
     * calls this rather than reading the config a second time, so the two can never
     * independently drift (the same drift class
     * `Gateway/Validator/TransactionValidator::expectedSubunits()` exists to
     * prevent). Settlement uses isOrderInTestMode().
     *
     * @return bool
     */
    public function isTestMode(): bool
    {
        return $this->readTestMode(null);
    }

    /**
     * The mode an order's charge must be in: its own store's setting, not the current store's.
     *
     * @param OrderInterface $order
     * @return bool
     */
    public function isOrderInTestMode(OrderInterface $order): bool
    {
        $storeId = $order->getStoreId();

        // A deleted store view leaves no setting to read, and a null id would read the current store's.
        return $storeId !== null && $this->readTestMode($storeId);
    }

    /**
     * @param int|string|null $storeId Null reads the current store
     */
    private function readTestMode($storeId): bool
    {
        return (bool) $this->paymentHelper
            ->getMethodInstance(PaystackModel::CODE)
            ->getConfigData('test_mode', $storeId);
    }

    /**
     * Initialize a transaction (Standard/Redirect flow).
     *
     * @param array $params
     * @return object Decoded JSON response with ->data->authorization_url
     * @throws ApiException
     */
    public function initializeTransaction(array $params): object
    {
        return $this->request('POST', '/transaction/initialize', $params);
    }

    /**
     * Verify a transaction by reference.
     *
     * @param string $reference
     * @return object Decoded JSON response with ->data (reference, status, metadata, etc.)
     * @throws ApiException
     */
    public function verifyTransaction(string $reference): object
    {
        return $this->fetchTransaction($reference, self::DEFAULT_TIMEOUT);
    }

    /**
     * verifyTransaction() with a short limit, for checks a shopper is waiting on
     * and that may fail.
     *
     * @param string $reference
     * @param int    $timeout   Seconds, at least 1
     * @return object
     * @throws ApiException
     */
    public function lookUpTransaction(string $reference, int $timeout = 5): object
    {
        // curl reads 0 as no limit.
        return $this->fetchTransaction($reference, max(1, $timeout));
    }

    /**
     * @throws ApiException
     */
    private function fetchTransaction(string $reference, int $timeout): object
    {
        // curl collapses these dot segments, which turns the request into one for another route.
        if ($reference === '.' || $reference === '..') {
            throw new ApiException('Invalid transaction reference');
        }

        return $this->request('GET', '/transaction/verify/' . rawurlencode($reference), null, $timeout);
    }

    /**
     * Verify a webhook request against the active mode's signing secret and API key.
     *
     * @param string $rawBody           Raw request body from php://input
     * @param string $paystackSignature Value of the Paystack-Signature header, or ''
     * @param string $legacySignature   Value of the X-Paystack-Signature header, or ''
     * @return array{valid: bool, scheme: string|null, reason: string|null}
     */
    public function verifyWebhookSignature(
        string $rawBody,
        string $paystackSignature,
        string $legacySignature
    ): array {
        $signingSecret = $this->getModeConfig('webhook_secret');

        return $this->signatureVerifier->verify(
            $rawBody,
            $paystackSignature,
            $legacySignature,
            $signingSecret,
            $this->getSecretKey(),
            time()
        );
    }

    /**
     * Checks the X-Paystack-Signature header only, so it always returns false once a webhook signing
     * secret is configured.
     *
     * @deprecated Use verifyWebhookSignature(), which also accepts the Paystack-Signature header.
     *
     * @param string $rawBody   Raw request body from php://input
     * @param string $signature Value of the X-Paystack-Signature header
     * @return bool
     */
    public function validateWebhookSignature(string $rawBody, string $signature): bool
    {
        return $this->verifyWebhookSignature($rawBody, '', $signature)['valid'];
    }

    /**
     * Log a successful transaction to the Paystack plugin tracker.
     *
     * @param string $transactionReference
     * @param string $publicKey
     * @return void
     */
    public function logTransactionSuccess(string $transactionReference, string $publicKey): void
    {
        $url = 'https://plugin-tracker.paystackintegrations.com/log/charge_success';

        $fields = http_build_query([
            'plugin_name' => 'magento-2',
            'transaction_reference' => $transactionReference,
            'public_key' => $publicKey,
        ]);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
        ]);
        curl_exec($ch);
    }

    /**
     * @param string     $method  HTTP method (GET or POST)
     * @param string     $endpoint API path (e.g. /transaction/verify/ref)
     * @param array|null $data     POST body data (will be JSON-encoded)
     * @param int        $timeout  Seconds
     * @return object Decoded JSON response body
     * @throws ApiException
     */
    private function request(
        string $method,
        string $endpoint,
        ?array $data = null,
        int $timeout = self::DEFAULT_TIMEOUT
    ): object {
        $response = $this->transport->send(
            $method,
            $endpoint,
            $this->getSecretKey(),
            $data === null ? null : (string) json_encode($data),
            $timeout
        );

        if ($response['error'] !== null) {
            throw new ApiException('Paystack API request failed: ' . $response['error']);
        }

        $statusCode = $response['status'];
        $body = json_decode($response['body']);

        if (!$body) {
            throw new ApiException('Invalid JSON response from Paystack API', $statusCode);
        }

        if ($statusCode >= 400 || (isset($body->status) && !$body->status)) {
            $message = $body->message ?? 'Paystack API request failed';
            $paystackCode = $body->code ?? null;
            if ($statusCode === 403 && $message === PermissionChecker::SCOPE_DENIED_MESSAGE) {
                $permission = 'the permission this request needs';
                if (strpos($endpoint, '/transaction/') === 0) {
                    $permission = 'the ' . ($method === 'GET' ? 'Transactions read' : 'Transactions write')
                        . ' permission';
                }
                $message = 'Paystack refused this request: the restricted key is not allowed to make it. '
                    . "Give the key $permission in your Paystack Dashboard: Developers > API configuration > "
                    . 'Restricted API keys.';
            }
            throw new ApiException($message, $statusCode, null, is_string($paystackCode) ? $paystackCode : null);
        }

        return $body;
    }
}
