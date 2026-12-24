<?php

namespace Pstk\Paystack\Test\Unit\Gateway;

use PHPUnit\Framework\TestCase;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use Pstk\Paystack\Gateway\PaystackApiClient;
use Pstk\Paystack\Gateway\WebhookSignatureVerifier;
use Pstk\Paystack\Model\Payment\Paystack;
use Pstk\Paystack\Test\Unit\Fixture\WebhookSigning;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\MethodInterface;

class PaystackApiClientTest extends TestCase
{
    /** @var PaystackApiClient */
    private $client;

    /** @var MockObject|PaymentHelper */
    private $paymentHelper;

    /** @var MockObject|MethodInterface */
    private $paymentMethod;

    protected function setUp(): void
    {
        $this->paymentHelper = $this->createMock(PaymentHelper::class);
        $this->paymentMethod = $this->createMock(MethodInterface::class);

        $this->paymentHelper->method('getMethodInstance')
            ->with(Paystack::CODE)
            ->willReturn($this->paymentMethod);

        $this->client = new PaystackApiClient($this->paymentHelper);
    }

    public function testValidateWebhookSignatureValid(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                if ($field === 'test_mode') return true;
                if ($field === 'test_secret_key') return 'sk_test_secret123';
                return null;
            });

        $rawBody = '{"event":"charge.success","data":{"reference":"abc123"}}';
        $signature = hash_hmac('sha512', $rawBody, 'sk_test_secret123');

        $this->assertTrue($this->client->validateWebhookSignature($rawBody, $signature));
    }

    public function testValidateWebhookSignatureInvalid(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                if ($field === 'test_mode') return true;
                if ($field === 'test_secret_key') return 'sk_test_secret123';
                return null;
            });

        $rawBody = '{"event":"charge.success"}';
        $forgedSignature = hash_hmac('sha512', $rawBody, 'wrong_key');

        $this->assertFalse($this->client->validateWebhookSignature($rawBody, $forgedSignature));
    }

    public function testValidateWebhookSignatureUsesLiveKeyWhenNotTestMode(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                if ($field === 'test_mode') return false;
                if ($field === 'live_secret_key') return 'sk_live_real456';
                return null;
            });

        $rawBody = '{"event":"charge.success"}';
        $signature = hash_hmac('sha512', $rawBody, 'sk_live_real456');

        $this->assertTrue($this->client->validateWebhookSignature($rawBody, $signature));
    }

    public function testValidateWebhookSignatureEmptySignatureFails(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                if ($field === 'test_mode') return true;
                if ($field === 'test_secret_key') return 'sk_test_secret123';
                return null;
            });

        $this->assertFalse($this->client->validateWebhookSignature('body', ''));
    }

    public function testIsTestModeTrueWhenConfigTestModeIsOn(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                if ($field === 'test_mode') return true;
                return null;
            });

        $this->assertTrue($this->client->isTestMode());
    }

    public function testIsTestModeFalseWhenConfigTestModeIsOff(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                if ($field === 'test_mode') return false;
                return null;
            });

        $this->assertFalse($this->client->isTestMode());
    }

    /**
     * @return array<string, array{0: int|string}>
     */
    public static function storeIdProvider(): array
    {
        return ['id as the order row holds it' => ['3'], 'integer id' => [3]];
    }

    /**
     * @param int|string $storeId
     * @dataProvider storeIdProvider
     */
    public function testAnOrdersModeIsReadFromItsOwnStore($storeId): void
    {
        $this->paymentMethod->expects($this->once())
            ->method('getConfigData')
            ->with('test_mode', $this->identicalTo($storeId))
            ->willReturn('1');
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn($storeId);

        $this->assertTrue($this->client->isOrderInTestMode($order));
    }

    public function testTheOrderOfADeletedStoreViewIsLive(): void
    {
        $this->paymentMethod->method('getConfigData')->willReturn('1');
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(null);

        $this->assertFalse($this->client->isOrderInTestMode($order));
    }

    public function testTheKeyInUseFollowsTheCurrentStore(): void
    {
        $asked = [];
        $this->paymentMethod->method('getConfigData')->willReturnCallback(
            function ($field, $storeId = null) use (&$asked) {
                if ($field === 'test_mode') {
                    $asked[] = $storeId;
                }

                return null;
            }
        );
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn('3');

        $this->client->isOrderInTestMode($order);
        $this->client->verifyWebhookSignature('body', '', '');

        // The order's read, then the signing secret's and the key's.
        $this->assertSame(['3', null, null], $asked);
    }

    /**
     * An unconfigured/empty secret key makes hash_hmac(..., '') computable by
     * anyone, so it must never be allowed to trivially satisfy the signature
     * check — even a signature genuinely computed against the empty key must
     * be rejected.
     */
    public function testValidateWebhookSignatureEmptySecretKeyFails(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                if ($field === 'test_mode') return true;
                if ($field === 'test_secret_key') return '';
                return null;
            });

        $rawBody = '{"event":"charge.success"}';
        $signatureComputedAgainstEmptyKey = hash_hmac('sha512', $rawBody, '');

        $this->assertFalse($this->client->validateWebhookSignature($rawBody, $signatureComputedAgainstEmptyKey));
    }

    /**
     * The real unconfigured-config shape: `getConfigData()` returns `null` for
     * an unset field (the `?? null` default this test's callback simulates via
     * falling through to `return null`), not an already-empty string —
     * `getSecretKey()`'s `(string)` cast turns that into `''`, and this
     * confirms the cast-then-guard chain rejects it end to end, not just the
     * already-empty-string shortcut above.
     */
    public function testValidateWebhookSignatureNullSecretKeyFails(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                if ($field === 'test_mode') return true;
                if ($field === 'test_secret_key') return null;
                return null;
            });

        $rawBody = '{"event":"charge.success"}';
        $signatureComputedAgainstEmptyKey = hash_hmac('sha512', $rawBody, '');

        $this->assertFalse($this->client->validateWebhookSignature($rawBody, $signatureComputedAgainstEmptyKey));
    }

    public function testValidateWebhookSignatureTampered(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                if ($field === 'test_mode') return true;
                if ($field === 'test_secret_key') return 'sk_test_secret123';
                return null;
            });

        $originalBody = '{"event":"charge.success","data":{"amount":10000}}';
        $signature = hash_hmac('sha512', $originalBody, 'sk_test_secret123');

        $tamperedBody = '{"event":"charge.success","data":{"amount":1}}';

        $this->assertFalse($this->client->validateWebhookSignature($tamperedBody, $signature));
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function modeProvider(): array
    {
        return ['test mode' => [true], 'live mode' => [false]];
    }

    /**
     * @dataProvider modeProvider
     */
    public function testVerifyWebhookSignatureUsesTheActiveModesSigningSecret(bool $testMode): void
    {
        $secrets = ['test' => WebhookSigning::secret(), 'live' => WebhookSigning::otherSecret()];
        $this->configure([
            'test_mode' => $testMode,
            'test_webhook_secret' => $secrets['test'],
            'live_webhook_secret' => $secrets['live'],
        ]);
        $active = $testMode ? 'test' : 'live';
        $inactive = $testMode ? 'live' : 'test';
        $rawBody = '{"event":"charge.success"}';

        $header = WebhookSigning::signedHeader($rawBody, $secrets[$active], time(), 'kid');
        $result = $this->client->verifyWebhookSignature($rawBody, $header, '');
        $this->assertSame(['valid' => true, 'scheme' => 'signing_secret', 'reason' => null], $result);

        $header = WebhookSigning::signedHeader($rawBody, $secrets[$inactive], time(), 'kid');
        $result = $this->client->verifyWebhookSignature($rawBody, $header, '');
        $this->assertFalse($result['valid']);
    }

    /**
     * @dataProvider modeProvider
     */
    public function testVerifyWebhookSignatureUsesTheActiveModesSecretKeyWithoutASigningSecret(bool $testMode): void
    {
        $keys = ['test' => WebhookSigning::secretKey(), 'live' => 'sk_' . 'live_' . str_repeat('cd34', 8)];
        $this->configure([
            'test_mode' => $testMode,
            'test_secret_key' => $keys['test'],
            'live_secret_key' => $keys['live'],
        ]);
        $rawBody = '{"event":"charge.success"}';
        $signature = WebhookSigning::legacySignature($rawBody, $keys[$testMode ? 'test' : 'live']);

        $result = $this->client->verifyWebhookSignature($rawBody, '', $signature);

        $this->assertSame(['valid' => true, 'scheme' => 'secret_key', 'reason' => null], $result);
    }

    /**
     * @dataProvider modeProvider
     */
    public function testVerifyWebhookSignatureIgnoresTheOtherModesSigningSecret(bool $testMode): void
    {
        $key = 'sk_' . ($testMode ? 'test_' : 'live_') . str_repeat('ab12', 8);
        $this->configure([
            'test_mode' => $testMode,
            ($testMode ? 'test_secret_key' : 'live_secret_key') => $key,
            ($testMode ? 'live_webhook_secret' : 'test_webhook_secret') => WebhookSigning::otherSecret(),
        ]);
        $rawBody = '{"event":"charge.success"}';

        $result = $this->client->verifyWebhookSignature($rawBody, '', WebhookSigning::legacySignature($rawBody, $key));

        $this->assertSame(['valid' => true, 'scheme' => 'secret_key', 'reason' => null], $result);
    }

    public function testDeprecatedWrapperRefusesTheOldHeaderWhenASigningSecretIsSet(): void
    {
        $key = WebhookSigning::secretKey();
        $this->configure([
            'test_mode' => true,
            'test_secret_key' => $key,
            'test_webhook_secret' => WebhookSigning::secret(),
        ]);
        $rawBody = '{"event":"charge.success"}';

        $signature = WebhookSigning::legacySignature($rawBody, $key);

        $this->assertFalse($this->client->validateWebhookSignature($rawBody, $signature));
    }

    public function testDeprecatedWrapperRefusesASignedHeaderValueWhenASigningSecretIsSet(): void
    {
        $secret = WebhookSigning::secret();
        $this->configure(['test_mode' => true, 'test_webhook_secret' => $secret]);
        $rawBody = '{"event":"charge.success"}';
        $header = WebhookSigning::signedHeader($rawBody, $secret, time(), 'kid');

        $this->assertTrue($this->client->verifyWebhookSignature($rawBody, $header, '')['valid']);
        $this->assertFalse($this->client->validateWebhookSignature($rawBody, $header));
    }

    public function testInjectedVerifierIsUsed(): void
    {
        $this->configure(['test_mode' => true]);
        $verdict = ['valid' => false, 'scheme' => null, 'reason' => 'from the injected verifier'];
        $verifier = $this->createMock(WebhookSignatureVerifier::class);
        $verifier->expects($this->once())
            ->method('verify')
            ->with('body', 'new header', 'old header', '', '')
            ->willReturn($verdict);
        $client = new PaystackApiClient($this->paymentHelper, $verifier);

        $this->assertSame($verdict, $client->verifyWebhookSignature('body', 'new header', 'old header'));
    }

    private function configure(array $config): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) use ($config) {
                return $config[$field] ?? null;
            });
    }
}
