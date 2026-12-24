<?php

namespace Pstk\Paystack\Gateway;

use Magento\Payment\Helper\Data as PaymentHelper;
use Pstk\Paystack\Gateway\Exception\ApiException;
use Pstk\Paystack\Model\Payment\Paystack as PaystackModel;

class PaystackApiClient
{
    private const BASE_URL = 'https://api.paystack.co';

    /** @var PaymentHelper */
    private $paymentHelper;

    /** @var string|null */
    private $secretKey;

    /** @var WebhookSignatureVerifier */
    private $signatureVerifier;

    public function __construct(PaymentHelper $paymentHelper, ?WebhookSignatureVerifier $signatureVerifier = null)
    {
        $this->paymentHelper = $paymentHelper;
        $this->signatureVerifier = $signatureVerifier ?: new WebhookSignatureVerifier();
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
     * Whether the store is configured for Paystack test mode. The single
     * source of truth for `payment/pstk_paystack/test_mode` — `getModeConfig()`
     * calls this internally rather than reading the config a second time, so
     * the two can never independently drift (the same drift class
     * `Gateway/Validator/TransactionValidator::expectedSubunits()` exists to
     * prevent).
     *
     * @return bool
     */
    public function isTestMode(): bool
    {
        return (bool) $this->paymentHelper
            ->getMethodInstance(PaystackModel::CODE)
            ->getConfigData('test_mode');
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
        return $this->request('GET', '/transaction/verify/' . rawurlencode($reference));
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
     * @return object Decoded JSON response body
     * @throws ApiException
     */
    private function request(string $method, string $endpoint, ?array $data = null): object
    {
        $url = self::BASE_URL . $endpoint;

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->getSecretKey(),
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT => 30,
        ]);

        if ($method === 'POST' && $data !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }

        $response = curl_exec($ch);

        if (curl_errno($ch)) {
            $error = curl_error($ch);
            throw new ApiException('Paystack API request failed: ' . $error);
        }

        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // Note: curl_close() is intentionally omitted. Since PHP 8.0 the curl handle is a
        // \CurlHandle object that is freed automatically, and calling curl_close() emits a
        // deprecation notice on PHP 8.5 which Magento escalates to an exception — that was
        // aborting verifyPayment() after a successful charge ("payment verification failed"
        // while the payment went through).

        $body = json_decode($response);

        if (!$body) {
            throw new ApiException('Invalid JSON response from Paystack API', $statusCode);
        }

        if ($statusCode >= 400 || (isset($body->status) && !$body->status)) {
            $message = $body->message ?? 'Paystack API request failed';
            throw new ApiException($message, $statusCode);
        }

        return $body;
    }
}
