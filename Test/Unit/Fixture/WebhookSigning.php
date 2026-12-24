<?php

namespace Pstk\Paystack\Test\Unit\Fixture;

/**
 * Signs independently of the production verifier, so a fault there cannot cancel itself out.
 */
class WebhookSigning
{
    public static function secret(): string
    {
        return 'whsec_' . str_repeat('ab12', 16);
    }

    public static function otherSecret(): string
    {
        return 'whsec_' . str_repeat('zz99', 16);
    }

    public static function secretKey(): string
    {
        return 'sk_' . 'test_' . str_repeat('cd34', 8);
    }

    public static function signedHeader(string $body, string $secret, int $timestamp, string $keyId): string
    {
        return 't=' . $timestamp . ',v1=' . $keyId . ':' . hash_hmac('sha512', $timestamp . '.' . $body, $secret);
    }

    public static function legacySignature(string $body, string $key): string
    {
        return hash_hmac('sha512', $body, $key);
    }
}
