<?php

namespace Pstk\Paystack\Test\Unit\Gateway\RestrictedKey;

use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Gateway\RestrictedKey\KeyFormat;
use Pstk\Paystack\Test\Unit\Fixture\RestrictedKeys;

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
            'exactly three asterisks' => ['whsec_' . 'ab12cd34' . '***' . 'ef56gh78'],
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

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function restrictedKeyProvider(): array
    {
        $prefix = 'rk_' . 'test_';
        $body = str_repeat('a1B2', 4);
        $cases = [
            'live' => ['rk_' . 'live_' . $body, true],
            'punctuated' => [RestrictedKeys::punctuated(), true],
            '16 characters' => [$prefix . $body, true],
            '256 characters' => [$prefix . str_repeat('a1B2', 64), true],
            '257 characters' => [$prefix . str_repeat('a1B2', 64) . 'a', false],
            '15 characters' => [$prefix . substr($body, 0, 15), false],
            'one repeated character' => [$prefix . str_repeat('a', 32), true],
            'body starting with a doubled character' => [$prefix . 'aa' . $body, true],
            'two asterisks and two dots' => [$prefix . '**..' . $body, true],
            'asterisk mask at the start' => [$prefix . str_repeat('*', 12) . $body, true],
            'asterisk mask in the middle' => [$prefix . $body . '***' . $body, true],
            'asterisk mask at the end' => [$prefix . $body . str_repeat('*', 12), true],
            'dot mask' => [$prefix . $body . '...' . $body, true],
            'secret key' => [RestrictedKeys::secret(), false],
            'public key' => [RestrictedKeys::publicKey(), false],
            'no mode' => ['rk_' . $body . $body, false],
            'other mode word' => ['rk_' . 'prod_' . $body, false],
            'upper case prefix' => ['RK_' . 'TEST_' . $body, false],
            'trailing newline' => [$prefix . $body . "\n", false],
            'leading space' => [' ' . $prefix . $body, false],
            'non-ASCII' => [$prefix . $body . "\xc3\xa9", false],
        ];
        foreach ([' ', '"', "'", '<', '>', '\\', "\x7f", "\0"] as $character) {
            $cases['character ' . bin2hex($character)] = [$prefix . $body . $character . $body, false];
        }

        return $cases;
    }

    /**
     * @dataProvider restrictedKeyProvider
     */
    public function testRestrictedKeyShape(string $value, bool $expected): void
    {
        $this->assertSame($expected, KeyFormat::isRestrictedKey($value));
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function keyModeProvider(): array
    {
        return [
            'restricted test' => [RestrictedKeys::restricted(), 'test'],
            'restricted live' => [RestrictedKeys::restricted('live'), 'live'],
            'secret live' => [RestrictedKeys::secret('live'), 'live'],
            'public test' => [RestrictedKeys::publicKey(), 'test'],
            'no underscore' => ['rk_' . 'testing', null],
            'unknown prefix' => ['ak_' . 'test_abc', null],
            'not at the start' => ['x' . RestrictedKeys::restricted(), null],
            'empty' => ['', null],
        ];
    }

    /**
     * @dataProvider keyModeProvider
     */
    public function testModeComesFromThePrefix(string $value, ?string $mode): void
    {
        $this->assertSame($mode, KeyFormat::mode($value));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function containedSecretProvider(): array
    {
        $body = 'test_' . str_repeat('ab12', 8);
        $cases = [];
        foreach (['sk_', 'rk_', 'whsec_'] as $prefix) {
            $secret = $prefix . $body;
            $cases += [
                "$prefix alone" => [$secret, true],
                "$prefix after a space" => ['key ' . $secret, true],
                "$prefix after a newline" => ["key\n" . $secret, true],
                "$prefix after a comma" => [RestrictedKeys::publicKey() . ',' . $secret, true],
                "$prefix after a semicolon" => [RestrictedKeys::publicKey() . ';' . $secret, true],
                "$prefix after a slash" => [RestrictedKeys::publicKey() . '/' . $secret, true],
                "$prefix in double quotes" => ['"' . $secret . '"', true],
                "$prefix in single quotes" => ["'" . $secret . "'", true],
                "$prefix after key=" => ['key=' . $secret, true],
                "$prefix after a non-breaking space" => ["key\xc2\xa0" . $secret, true],
                "$prefix after an underscore" => ['my_' . $secret, true],
                "$prefix after a letter" => ['a' . $secret, true],
                "$prefix after a capital" => ['A' . $secret, true],
                "$prefix after a digit" => ['1' . $secret, true],
                "$prefix glued onto a public key" => [RestrictedKeys::publicKey() . $secret, true],
            ];
        }
        // Without a mode after it, a key prefix inside a word is just part of the word.
        foreach (['sk_', 'rk_'] as $prefix) {
            $cases += [
                "$prefix after a letter, no mode" => ['a' . $prefix . str_repeat('ab12', 8), false],
                "$prefix after a capital, no mode" => ['A' . $prefix . str_repeat('ab12', 8), false],
                "$prefix after a digit, no mode" => ['1' . $prefix . str_repeat('ab12', 8), false],
                "$prefix after a letter, another word" => ['a' . $prefix . 'testing', false],
                "$prefix after a space, no mode" => ['a ' . $prefix . str_repeat('ab12', 8), true],
            ];
        }

        return $cases + [
            'test public key' => [RestrictedKeys::publicKey(), false],
            'live public key' => [RestrictedKeys::publicKey('live'), false],
            'hex public key' => ['pk_' . 'live_' . str_repeat('0123456789abcdef', 3), false],
            'two public keys' => [RestrictedKeys::publicKey() . ',' . RestrictedKeys::publicKey('live'), false],
            'task_runner' => ['task_runner', false],
            'risk_' => ['risk_' . 'score', false],
            'desk_' => ['front desk_' . 'phone', false],
            'empty' => ['', false],
        ];
    }

    /**
     * @dataProvider containedSecretProvider
     */
    public function testASecretIsFoundWhereverItsFullPrefixAppears(string $value, bool $expected): void
    {
        $this->assertSame($expected, KeyFormat::containsSecret($value));
    }

    public function testRestrictedPrefixIsRecognisedWhateverFollows(): void
    {
        $this->assertTrue(KeyFormat::hasRestrictedPrefix(RestrictedKeys::restricted()));
        $this->assertTrue(KeyFormat::hasRestrictedPrefix('rk_' . 'x'));
        $this->assertFalse(KeyFormat::hasRestrictedPrefix(RestrictedKeys::secret()));
        $this->assertFalse(KeyFormat::hasRestrictedPrefix(' ' . RestrictedKeys::restricted()));
        $this->assertFalse(KeyFormat::hasRestrictedPrefix(''));
    }

    public function testPublicKeyIsRecognisedByItsPrefix(): void
    {
        $this->assertTrue(KeyFormat::isPublicKey(RestrictedKeys::publicKey()));
        $this->assertFalse(KeyFormat::isPublicKey(RestrictedKeys::restricted()));
        $this->assertFalse(KeyFormat::isPublicKey('x' . RestrictedKeys::publicKey()));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function publicKeyShapeProvider(): array
    {
        $key = RestrictedKeys::publicKey();

        return [
            'test key' => [$key, true],
            'live key' => [RestrictedKeys::publicKey('live'), true],
            'no mode' => ['pk_' . str_repeat('a', 32), false],
            'prefix only' => ['pk_' . 'test_', false],
            'text before' => ["x$key", false],
            'space before' => [" $key", false],
            'trailing newline' => ["$key\n", false],
            'two keys' => ["$key $key", false],
            'punctuation' => ["$key-", false],
            'restricted key' => [RestrictedKeys::restricted(), false],
        ];
    }

    /**
     * @dataProvider publicKeyShapeProvider
     */
    public function testPublicKeyShapeCoversTheWholeValue(string $value, bool $expected): void
    {
        $this->assertSame($expected, KeyFormat::isPublicKeyShape($value));
    }
}
