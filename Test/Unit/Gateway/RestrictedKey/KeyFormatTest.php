<?php

namespace Pstk\Paystack\Test\Unit\Gateway\RestrictedKey;

use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Gateway\RestrictedKey\KeyFormat;

class KeyFormatTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function acceptedProvider(): array
    {
        return [
            'exactly 16 characters' => ['whsec_' . 'ab12cd34ef56gh78'],
            'mixed case' => ['whsec_' . 'AbCdEfGhIjKlMnOp'],
            'punctuation' => ['whsec_' . '!#$%&*+-./:=?@^~'],
            '64 hex' => ['whsec_' . str_repeat('0a1b2c3d', 8)],
            'body starting with a doubled character' => ['whsec_' . 'aab12cd34ef56gh78'],
        ];
    }

    /**
     * @dataProvider acceptedProvider
     */
    public function testSigningSecretShapeIsAccepted(string $value): void
    {
        $this->assertTrue(KeyFormat::isWebhookSecret($value));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedProvider(): array
    {
        return [
            '15 characters' => ['whsec_' . 'ab12cd34ef56gh7'],
            'non-ASCII character' => ['whsec_' . 'ab12cd34ef56gh78' . "\xc3\xa9"],
            'inner space' => ['whsec_' . 'ab12cd34 ef56gh78ij90kl12'],
            'trailing newline' => ['whsec_' . 'ab12cd34ef56gh78' . "\n"],
            'one repeated character' => ['whsec_' . str_repeat('x', 64)],
            'masked with asterisks' => ['whsec_' . str_repeat('*', 64)],
            'text before the prefix' => ['x' . 'whsec_' . 'ab12cd34ef56gh78'],
            'upper case prefix' => ['WHSEC_' . 'ab12cd34ef56gh78'],
            'asterisk mask at the start' => ['whsec_' . str_repeat('*', 12) . 'ab12cd34'],
            'asterisk mask in the middle' => ['whsec_' . 'ab12' . str_repeat('*', 12) . 'cd34'],
            'asterisk mask at the end' => ['whsec_' . 'ab12cd34' . str_repeat('*', 12)],
            'dot mask' => ['whsec_' . 'ab12cd34' . str_repeat('.', 3) . 'ef56gh78'],
        ];
    }

    /**
     * @dataProvider refusedProvider
     */
    public function testOtherShapesAreRefused(string $value): void
    {
        $this->assertFalse(KeyFormat::isWebhookSecret($value));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function secretKeyProvider(): array
    {
        return [
            'test secret key' => ['sk_' . 'test_' . str_repeat('ab12', 8)],
            'live secret key' => ['sk_' . 'live_' . str_repeat('ab12', 8)],
        ];
    }

    /**
     * @dataProvider secretKeyProvider
     */
    public function testSecretKeyIsRecognised(string $value): void
    {
        $this->assertTrue(KeyFormat::isSecretKey($value));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonSecretKeyProvider(): array
    {
        return [
            'restricted key' => ['rk_' . 'test_' . str_repeat('ab12', 8)],
            'public key' => ['pk_' . 'test_' . str_repeat('ab12', 8)],
            'empty' => [''],
            'leading space' => [' ' . 'sk_' . 'test_' . str_repeat('ab12', 8)],
            'sk_ after another character' => ['x' . 'sk_' . 'test_' . str_repeat('ab12', 8)],
        ];
    }

    /**
     * @dataProvider nonSecretKeyProvider
     */
    public function testOtherKeysAreNotSecretKeys(string $value): void
    {
        $this->assertFalse(KeyFormat::isSecretKey($value));
    }
}
