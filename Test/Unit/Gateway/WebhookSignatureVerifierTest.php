<?php

namespace Pstk\Paystack\Test\Unit\Gateway;

use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Gateway\WebhookSignatureVerifier;
use Pstk\Paystack\Test\Unit\Fixture\WebhookSigning;

class WebhookSignatureVerifierTest extends TestCase
{
    private const BODY = '{"event":"charge.success","data":{"reference":"abc123","amount":10000}}';

    private const NOW = 1700000000;

    private const NO_MATCH = 'Paystack-Signature does not match';

    private const NO_HEADER = 'missing Paystack-Signature header';

    private const MALFORMED = 'malformed Paystack-Signature header';

    private const STALE = 'Paystack-Signature timestamp is outside the 300 second tolerance';

    private const BAD_SECRET = 'the configured webhook signing secret is not a valid signing secret';

    private const NOT_A_SECRET_KEY = 'no webhook signing secret is configured, and the API key is not a secret key';

    private const NO_LEGACY_MATCH = 'X-Paystack-Signature does not match';

    /** @var WebhookSignatureVerifier */
    private $verifier;

    protected function setUp(): void
    {
        $this->verifier = new WebhookSignatureVerifier();
    }

    private static function signature(int $timestamp, ?string $secret = null): string
    {
        return hash_hmac('sha512', $timestamp . '.' . self::BODY, $secret ?? WebhookSigning::secret());
    }

    private static function header(int $timestamp = self::NOW, ?string $secret = null): string
    {
        return WebhookSigning::signedHeader(self::BODY, $secret ?? WebhookSigning::secret(), $timestamp, 'kid1');
    }

    private function verifySigned(string $header, string $body = self::BODY): array
    {
        $secret = WebhookSigning::secret();

        return $this->verifier->verify($body, $header, '', $secret, WebhookSigning::secretKey(), self::NOW);
    }

    private function assertAccepted(string $scheme, array $result): void
    {
        $this->assertSame(['valid' => true, 'scheme' => $scheme, 'reason' => null], $result);
    }

    private function assertRefused(string $reason, array $result): void
    {
        $this->assertSame(['valid' => false, 'scheme' => null, 'reason' => $reason], $result);
        foreach ([WebhookSigning::secret(), WebhookSigning::secretKey(), 'charge.success', 'abc123'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $result['reason']);
        }
    }

    public function testValidSigningSecretSignature(): void
    {
        $this->assertAccepted('signing_secret', $this->verifySigned(self::header()));
    }

    public function testSignatureWithoutKeyIdAndInUpperCaseIsAccepted(): void
    {
        $header = 't=' . self::NOW . ', v1=' . strtoupper(self::signature(self::NOW));

        $this->assertAccepted('signing_secret', $this->verifySigned($header));
    }

    public function testTamperedBodyIsRefused(): void
    {
        $this->assertRefused(self::NO_MATCH, $this->verifySigned(self::header(), str_replace('10000', '1', self::BODY)));
    }

    public function testWrongSecretIsRefused(): void
    {
        $header = self::header(self::NOW, WebhookSigning::otherSecret());

        $this->assertRefused(self::NO_MATCH, $this->verifySigned($header));
    }

    public function testMissingHeaderIsRefused(): void
    {
        $this->assertRefused(self::NO_HEADER, $this->verifySigned(''));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedHeaderProvider(): array
    {
        $signature = self::signature(self::NOW);

        return [
            'no t' => ['v1=kid1:' . $signature],
            'non-numeric t' => ['t=now,v1=kid1:' . $signature],
            'signed t' => ['t=+' . self::NOW . ',v1=kid1:' . $signature],
            '19 digit t' => ['t=' . str_repeat('9', 19) . ',v1=kid1:' . $signature],
            '20 digit t' => ['t=' . str_repeat('9', 20) . ',v1=kid1:' . $signature],
            '400 digit t' => ['t=' . str_repeat('9', 400) . ',v1=kid1:' . $signature],
            'v0 only' => ['t=' . self::NOW . ',v0=kid1:' . $signature],
            'no v1' => ['t=' . self::NOW],
            'junk' => ['junk'],
            'only separators' => [',,=,'],
        ];
    }

    /**
     * @dataProvider malformedHeaderProvider
     */
    public function testMalformedHeaderIsRefused(string $header): void
    {
        $this->assertRefused(self::MALFORMED, $this->verifySigned($header));
    }

    public function testCorrectHashUnderAnUnknownSchemeIsRefused(): void
    {
        $header = 't=' . self::NOW . ',v0=kid1:' . self::signature(self::NOW) . ',v1=kid1:' . str_repeat('0', 128);

        $this->assertRefused(self::NO_MATCH, $this->verifySigned($header));
    }

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function toleranceProvider(): array
    {
        return [
            '299s old' => [-299, true],
            '300s old' => [-300, true],
            '301s old' => [-301, false],
            '299s ahead' => [299, true],
            '300s ahead' => [300, true],
            '301s ahead' => [301, false],
        ];
    }

    /**
     * @dataProvider toleranceProvider
     */
    public function testTimestampTolerance(int $offset, bool $valid): void
    {
        $result = $this->verifySigned(self::header(self::NOW + $offset));

        if ($valid) {
            $this->assertAccepted('signing_secret', $result);
        } else {
            $this->assertRefused(self::STALE, $result);
        }
    }

    public function testAnyMatchingSignatureDuringRotationPasses(): void
    {
        $match = self::signature(self::NOW);
        $other = self::signature(self::NOW, WebhookSigning::otherSecret());
        $prefix = 't=' . self::NOW;

        $this->assertAccepted('signing_secret', $this->verifySigned("$prefix,v1=a:$match,v1=b:$other"));
        $this->assertAccepted('signing_secret', $this->verifySigned("$prefix,v1=a:$other,v1=b:$match"));
    }

    public function testKeyIdContainingColonsIsIgnored(): void
    {
        $header = 't=' . self::NOW . ',v1=a:b:' . self::signature(self::NOW);

        $this->assertAccepted('signing_secret', $this->verifySigned($header));
    }

    public function testSigningSecretNeverFallsBackToTheOldHeader(): void
    {
        $legacy = WebhookSigning::legacySignature(self::BODY, WebhookSigning::secretKey());

        $secret = WebhookSigning::secret();

        $result = $this->verifier->verify(self::BODY, '', $legacy, $secret, WebhookSigning::secretKey(), self::NOW);

        $this->assertRefused(self::NO_HEADER, $result);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function badNewHeaderProvider(): array
    {
        return [
            'mismatched' => [self::header(self::NOW, WebhookSigning::otherSecret()), self::NO_MATCH],
            'stale' => [self::header(self::NOW - 301), self::STALE],
            'malformed' => ['junk', self::MALFORMED],
        ];
    }

    /**
     * @dataProvider badNewHeaderProvider
     */
    public function testBadNewHeaderIsNotRescuedByAValidOldHeader(string $header, string $reason): void
    {
        $legacy = WebhookSigning::legacySignature(self::BODY, WebhookSigning::secretKey());

        $secret = WebhookSigning::secret();

        $result = $this->verifier->verify(self::BODY, $header, $legacy, $secret, WebhookSigning::secretKey(), self::NOW);

        $this->assertRefused($reason, $result);
    }

    public function testSecretKeyStoreWithoutASigningSecretIgnoresTheNewHeader(): void
    {
        $legacy = WebhookSigning::legacySignature(self::BODY, WebhookSigning::secretKey());

        $key = WebhookSigning::secretKey();

        $result = $this->verifier->verify(self::BODY, self::header(), $legacy, '', $key, self::NOW);

        $this->assertAccepted('secret_key', $result);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusableSecretProvider(): array
    {
        return [
            'short' => ['whsec_' . 'ab12cd34ef56gh7'],
            'single space' => [' '],
            'wrong prefix' => ['secret_' . str_repeat('ab12', 16)],
            'trailing newline' => [WebhookSigning::secret() . "\n"],
        ];
    }

    /**
     * Both headers are signed with exactly what is configured, so only the shape check can refuse.
     *
     * @dataProvider unusableSecretProvider
     */
    public function testMalformedSigningSecretIsRefused(string $secret): void
    {
        $legacy = WebhookSigning::legacySignature(self::BODY, WebhookSigning::secretKey());

        $result = $this->verifier->verify(
            self::BODY,
            self::header(self::NOW, $secret),
            $legacy,
            $secret,
            WebhookSigning::secretKey(),
            self::NOW
        );

        $this->assertRefused(self::BAD_SECRET, $result);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonSecretKeyProvider(): array
    {
        return [
            'restricted' => ['rk_' . 'test_' . str_repeat('ef56', 8)],
            'public' => ['pk_' . 'test_' . str_repeat('ef56', 8)],
            'empty' => [''],
            'unprefixed' => [str_repeat('ef56', 8)],
            'sk_ not at the start' => ['x' . 'sk_' . 'test_' . str_repeat('ef56', 8)],
        ];
    }

    /**
     * @dataProvider nonSecretKeyProvider
     */
    public function testKeyThatIsNotASecretKeyIsRefusedWithoutASigningSecret(string $key): void
    {
        $signature = WebhookSigning::legacySignature(self::BODY, $key);

        $result = $this->verifier->verify(self::BODY, self::header(), $signature, '', $key, self::NOW);

        $this->assertRefused(self::NOT_A_SECRET_KEY, $result);
    }

    public function testValidSecretKeySignature(): void
    {
        $signature = WebhookSigning::legacySignature(self::BODY, WebhookSigning::secretKey());

        $result = $this->verifier->verify(self::BODY, '', $signature, '', WebhookSigning::secretKey(), self::NOW);

        $this->assertAccepted('secret_key', $result);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function badLegacySignatureProvider(): array
    {
        $valid = WebhookSigning::legacySignature(self::BODY, WebhookSigning::secretKey());

        return [
            'missing' => ['', 'missing X-Paystack-Signature header'],
            'wrong key' => [WebhookSigning::legacySignature(self::BODY, 'wrong'), self::NO_LEGACY_MATCH],
            'upper case' => [strtoupper($valid), self::NO_LEGACY_MATCH],
        ];
    }

    /**
     * @dataProvider badLegacySignatureProvider
     */
    public function testInvalidSecretKeySignatureIsRefused(string $signature, string $reason): void
    {
        $result = $this->verifier->verify(self::BODY, '', $signature, '', WebhookSigning::secretKey(), self::NOW);

        $this->assertRefused($reason, $result);
    }
}
