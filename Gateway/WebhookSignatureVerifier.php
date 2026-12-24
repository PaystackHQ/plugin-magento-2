<?php

namespace Pstk\Paystack\Gateway;

use Pstk\Paystack\Gateway\RestrictedKey\KeyFormat;

/**
 * Verifies the `Paystack-Signature` header (webhook signing secret) and, while the store still
 * holds a secret key, the legacy `X-Paystack-Signature` header.
 */
class WebhookSignatureVerifier
{
    public const SCHEME_SIGNING_SECRET = 'signing_secret';

    public const SCHEME_SECRET_KEY = 'secret_key';

    private const TOLERANCE_SECONDS = 300;

    /**
     * A configured signing secret is the only thing accepted, so a leaked secret key cannot forge
     * webhooks. Reasons never include the body, a header or a secret.
     *
     * @param string $rawBody           The request body, exactly as received
     * @param string $paystackSignature The Paystack-Signature header, or ''
     * @param string $legacySignature   The X-Paystack-Signature header, or ''
     * @param string $signingSecret     The signing secret for the active mode, or ''
     * @param string $apiKey            The API key for the active mode, or ''
     * @param int    $now               Current Unix time
     * @return array{valid: bool, scheme: string|null, reason: string|null}
     */
    public function verify(
        string $rawBody,
        string $paystackSignature,
        string $legacySignature,
        #[\SensitiveParameter]
        string $signingSecret,
        #[\SensitiveParameter]
        string $apiKey,
        int $now
    ): array {
        if ($signingSecret !== '') {
            return $this->verifyWithSigningSecret($rawBody, $paystackSignature, $signingSecret, $now);
        }

        // Paystack never signs with a restricted key.
        if (!KeyFormat::isSecretKey($apiKey)) {
            return $this->fail('no webhook signing secret is configured, and the API key is not a secret key');
        }

        if ($legacySignature === '') {
            return $this->fail('missing X-Paystack-Signature header');
        }

        if (!hash_equals(hash_hmac('sha512', $rawBody, $apiKey), $legacySignature)) {
            return $this->fail('X-Paystack-Signature does not match');
        }

        return $this->pass(self::SCHEME_SECRET_KEY);
    }

    /**
     * The header is `t=<unix>,v1=<key id>:<hex>[,v1=...]`, each hex being HMAC-SHA512 of
     * `<t>.<body>` keyed with the whole secret. A secret rotation sends one v1 per live secret.
     *
     * @param string $rawBody
     * @param string $header
     * @param string $signingSecret
     * @param int $now
     * @return array{valid: bool, scheme: string|null, reason: string|null}
     */
    private function verifyWithSigningSecret(
        string $rawBody,
        string $header,
        #[\SensitiveParameter]
        string $signingSecret,
        int $now
    ): array {
        // Configuration routes that skip the backend model can store anything here.
        if (!KeyFormat::isWebhookSecret($signingSecret)) {
            return $this->fail('the configured webhook signing secret is not a valid signing secret');
        }

        if ($header === '') {
            return $this->fail('missing Paystack-Signature header');
        }

        $timestamp = '';
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            [$name, $value] = $pair;

            if ($name === 't') {
                $timestamp = $value;
            } elseif ($name === 'v1') {
                $colon = strrpos($value, ':');
                $signatures[] = $colon === false ? $value : substr($value, $colon + 1);
            }
        }

        if (!preg_match('/\A\d{1,15}\z/', $timestamp) || !$signatures) {
            return $this->fail('malformed Paystack-Signature header');
        }

        if (abs($now - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return $this->fail(
                'Paystack-Signature timestamp is outside the ' . self::TOLERANCE_SECONDS . ' second tolerance'
            );
        }

        $expected = hash_hmac('sha512', $timestamp . '.' . $rawBody, $signingSecret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, strtolower($signature))) {
                return $this->pass(self::SCHEME_SIGNING_SECRET);
            }
        }

        return $this->fail('Paystack-Signature does not match');
    }

    /**
     * @param string $scheme
     * @return array{valid: bool, scheme: string|null, reason: string|null}
     */
    private function pass(string $scheme): array
    {
        return ['valid' => true, 'scheme' => $scheme, 'reason' => null];
    }

    /**
     * @param string $reason
     * @return array{valid: bool, scheme: string|null, reason: string|null}
     */
    private function fail(string $reason): array
    {
        return ['valid' => false, 'scheme' => null, 'reason' => $reason];
    }
}
