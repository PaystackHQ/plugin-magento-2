<?php

namespace Pstk\Paystack\Test\Unit\Model\Ui;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Pstk\Paystack\Model\Ui\ConfigProvider;
use Pstk\Paystack\Model\Payment\Paystack;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\MethodInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class ConfigProviderTest extends TestCase
{
    /** @var ConfigProvider */
    private $configProvider;

    /** @var MockObject|MethodInterface */
    private $paymentMethod;

    /** @var MockObject|StoreManagerInterface */
    private $storeManager;

    /** @var MockObject|LoggerInterface */
    private $logger;

    protected function setUp(): void
    {
        $this->paymentMethod = $this->createMock(MethodInterface::class);

        $paymentHelper = $this->createMock(PaymentHelper::class);
        $paymentHelper->method('getMethodInstance')
            ->with(Paystack::CODE)
            ->willReturn($this->paymentMethod);

        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->configProvider = new ConfigProvider($paymentHelper, $this->storeManager, $this->logger);
    }

    private function setupStore(string $baseUrl = 'https://shop.example.com/'): void
    {
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn($baseUrl);
        $this->storeManager->method('getStore')->willReturn($store);
    }

    public function testGetConfigReturnsCorrectStructureTestMode(): void
    {
        $this->setupStore();

        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                return match ($field) {
                    'test_mode' => true,
                    'test_public_key' => 'pk_test_abc123',
                    'live_public_key' => 'pk_live_xyz',
                    'integration_type' => 'inline',
                    default => null,
                };
            });

        $config = $this->configProvider->getConfig();

        $this->assertArrayHasKey('payment', $config);
        $this->assertArrayHasKey(Paystack::CODE, $config['payment']);

        $pstk = $config['payment'][Paystack::CODE];
        $this->assertEquals('pk_test_abc123', $pstk['public_key']);
        $this->assertEquals('inline', $pstk['integration_type']);
        $this->assertEquals('https://shop.example.com/rest/', $pstk['api_url']);
        $this->assertEquals('https://shop.example.com/paystack/payment/setup', $pstk['integration_type_standard_url']);
        $this->assertEquals('https://shop.example.com/paystack/payment/recreate', $pstk['recreate_quote_url']);
    }

    public function testGetConfigUsesLiveKeyWhenNotTestMode(): void
    {
        $this->setupStore();

        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                return match ($field) {
                    'test_mode' => false,
                    'live_public_key' => 'pk_live_real',
                    'integration_type' => 'redirect',
                    default => null,
                };
            });

        $config = $this->configProvider->getConfig();

        $this->assertEquals('pk_live_real', $config['payment'][Paystack::CODE]['public_key']);
        $this->assertEquals('redirect', $config['payment'][Paystack::CODE]['integration_type']);
    }

    public function testGetConfigDefaultsToInlineIntegrationType(): void
    {
        $this->setupStore();

        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                return match ($field) {
                    'test_mode' => true,
                    'test_public_key' => 'pk_test_123',
                    'integration_type' => null,
                    default => null,
                };
            });

        $config = $this->configProvider->getConfig();

        $this->assertEquals('inline', $config['payment'][Paystack::CODE]['integration_type']);
    }

    public function testGetConfigReturnsEmptyOnException(): void
    {
        $paymentHelper = $this->createMock(PaymentHelper::class);
        $paymentHelper->method('getMethodInstance')
            ->willThrowException(new \Exception('Method not found'));

        $configProvider = new ConfigProvider(
            $paymentHelper,
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(LoggerInterface::class)
        );

        $this->assertEquals([], $configProvider->getConfig());
    }

    public function testGetPublicKeyTestMode(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                return match ($field) {
                    'test_mode' => true,
                    'test_public_key' => 'pk_test_xyz',
                    default => null,
                };
            });

        $this->assertEquals('pk_test_xyz', $this->configProvider->getPublicKey());
    }

    public function testGetPublicKeyLiveMode(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                return match ($field) {
                    'test_mode' => false,
                    'live_public_key' => 'pk_live_prod',
                    default => null,
                };
            });

        $this->assertEquals('pk_live_prod', $this->configProvider->getPublicKey());
    }

    public function testGetSecretKeyArrayTestMode(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                return match ($field) {
                    'test_mode' => true,
                    'test_secret_key' => 'sk_test_secret',
                    default => null,
                };
            });

        $this->assertEquals(['test' => 'sk_test_secret'], $this->configProvider->getSecretKeyArray());
    }

    public function testGetSecretKeyArrayLiveMode(): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) {
                return match ($field) {
                    'test_mode' => false,
                    'live_secret_key' => 'sk_live_secret',
                    default => null,
                };
            });

        $this->assertEquals(['live' => 'sk_live_secret'], $this->configProvider->getSecretKeyArray());
    }

    private function givenTestPublicKey($saved): void
    {
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($field) use ($saved) {
                return match ($field) {
                    'test_mode' => true,
                    'test_public_key' => $saved,
                    default => null,
                };
            });
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function secretInThePublicKeyFieldProvider(): array
    {
        return [
            'secret key' => ['sk_' . 'test_' . str_repeat('a', 40)],
            'restricted key' => ['rk_' . 'test_' . str_repeat('b', 40)],
            'signing secret' => ['whsec_' . str_repeat('c', 40)],
            'padded secret key' => ['  sk_' . 'live_' . str_repeat('d', 40) . ' '],
        ];
    }

    /**
     * @dataProvider secretInThePublicKeyFieldProvider
     */
    public function testASecretInThePublicKeyFieldIsNeverHandedOut(string $secret): void
    {
        $this->setupStore();
        $this->givenTestPublicKey($secret);

        $logged = [];
        $this->logger->method('warning')->willReturnCallback(function (...$args) use (&$logged) {
            $logged[] = $args;
        });

        $this->assertSame('', $this->configProvider->getPublicKey());
        $config = $this->configProvider->getConfig();

        $this->assertArrayNotHasKey('public_key', $config['payment'][Paystack::CODE]);
        $this->assertStringNotContainsString(trim($secret), json_encode($config));
        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString(trim($secret), json_encode($logged));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function noPublicKeyProvider(): array
    {
        return [
            'never saved' => [null],
            'empty' => [''],
            'blank' => ['   '],
            'not a key' => ['hello'],
        ];
    }

    /**
     * @param mixed $saved
     * @dataProvider noPublicKeyProvider
     */
    public function testWithoutAPublicKeyTheCheckoutConfigOmitsIt($saved): void
    {
        $this->setupStore();
        $this->givenTestPublicKey($saved);
        $this->logger->expects($this->never())->method('warning');

        $this->assertSame('', $this->configProvider->getPublicKey());
        $settings = $this->configProvider->getConfig()['payment'][Paystack::CODE];

        $this->assertSame(
            ['integration_type', 'api_url', 'integration_type_standard_url', 'recreate_quote_url'],
            array_keys($settings)
        );
    }

    public function testASavedPublicKeyIsTrimmedAndStillEmitted(): void
    {
        $this->setupStore();
        $publicKey = 'pk_' . 'test_' . str_repeat('e', 40);
        $this->givenTestPublicKey(" $publicKey\n");

        $this->assertSame($publicKey, $this->configProvider->getPublicKey());
        $this->assertSame($publicKey, $this->configProvider->getConfig()['payment'][Paystack::CODE]['public_key']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notOnePublicKeyProvider(): array
    {
        $public = 'pk_' . 'test_' . str_repeat('a', 40);
        $secret = 'sk_' . 'test_' . str_repeat('b', 40);

        return [
            'no mode' => ['pk_' . str_repeat('a', 40)],
            'prefix only' => ['pk_' . 'test_'],
            'two keys' => ["$public $secret"],
            'two lines' => ["$public\n$secret"],
            'key with a secret glued on' => [$public . $secret],
            'quoted' => ["\"$public\""],
            'markup' => [$public . '<b>'],
        ];
    }

    /**
     * @dataProvider notOnePublicKeyProvider
     */
    public function testOnlyASinglePublicKeyTokenIsHandedOut(string $saved): void
    {
        $this->setupStore();
        $this->givenTestPublicKey($saved);

        $this->assertSame('', $this->configProvider->getPublicKey());
        $this->assertArrayNotHasKey('public_key', $this->configProvider->getConfig()['payment'][Paystack::CODE]);
    }

    /**
     * @return array<string, array{0: bool, 1: string}>
     */
    public static function modeFieldProvider(): array
    {
        return ['test' => [true, 'test_public_key'], 'live' => [false, 'live_public_key']];
    }

    /**
     * @dataProvider modeFieldProvider
     */
    public function testTheWarningSaysToRevokeTheSecretAndNamesTheFieldToClear(bool $testMode, string $field): void
    {
        $secret = 'sk_' . 'test_' . str_repeat('f', 40);
        $this->paymentMethod->method('getConfigData')
            ->willReturnCallback(function ($asked) use ($testMode, $field, $secret) {
                return match ($asked) {
                    'test_mode' => $testMode,
                    $field => $secret,
                    default => null,
                };
            });

        $logged = [];
        $this->logger->method('warning')->willReturnCallback(function (...$args) use (&$logged) {
            $logged[] = $args;
        });

        $this->configProvider->getPublicKey();

        $this->assertCount(1, $logged);
        // A replacement comes first: revoking the key the store runs on would stop its payments.
        $this->assertSame(
            "Paystack: the public key field holds a secret, so treat it as exposed. If the store also uses it as its "
            . "key or signing secret, save a replacement first, then revoke it in Paystack and clear the field with: "
            . "bin/magento config:set payment/pstk_paystack/$field '' (add --scope and --scope-code for a value saved "
            . "per website or store view)",
            $logged[0][0]
        );
        $this->assertStringNotContainsString($secret, json_encode($logged));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function warnedProvider(): array
    {
        $secret = 'sk_' . 'test_' . str_repeat('b', 40);

        return [
            'at the start' => [$secret, true],
            'after a public key' => ['pk_' . 'test_abc ' . $secret, true],
            'on its own line' => ["label\n" . $secret, true],
            'inside a word' => ['task_runner', false],
            'glued on' => ['pk_' . 'test_abc' . $secret, true],
            'a prefix without a mode inside a word' => ['pk_' . 'test_abc' . 'sk_' . 'abc', false],
            'risk_' => ['risk_' . 'score', false],
            'desk_' => ['desk_' . 'phone', false],
        ];
    }

    /**
     * @dataProvider warnedProvider
     */
    public function testTheWarningIsForAValueThatHoldsASecret(string $saved, bool $warns): void
    {
        $this->givenTestPublicKey($saved);
        $this->logger->expects($warns ? $this->once() : $this->never())->method('warning');

        $this->assertSame('', $this->configProvider->getPublicKey());
    }

    /**
     * @return array<string, array{0: bool, 1: array<string, string>}>
     */
    public static function savedCredentialsProvider(): array
    {
        $value = function (string $type, string $mode, string $fill): string {
            return $type . '_' . $mode . '_' . str_repeat($fill, 8);
        };
        $secrets = function (string $keyType) use ($value): array {
            return [
                'test_secret_key' => $value($keyType, 'test', 'aa11'),
                'live_secret_key' => $value($keyType, 'live', 'bb22'),
                'test_webhook_secret' => 'whsec_' . str_repeat('cc33', 8),
                'live_webhook_secret' => 'whsec_' . str_repeat('dd44', 8),
            ];
        };
        $publicFields = function (string $test, string $live): array {
            return ['test_public_key' => $test, 'live_public_key' => $live];
        };

        $saved = [
            'restricted keys' => $secrets('rk')
                + $publicFields($value('pk', 'test', 'ee55'), $value('pk', 'live', 'ff66')),
            'secret keys' => $secrets('sk')
                + $publicFields($value('pk', 'test', 'ee55'), $value('pk', 'live', 'ff66')),
            'restricted keys in the public key fields' => $secrets('rk')
                + $publicFields($value('rk', 'test', '1a1a'), $value('rk', 'live', '2b2b')),
            'secret keys in the public key fields' => $secrets('sk')
                + $publicFields($value('sk', 'test', '3c3c'), $value('sk', 'live', '4d4d')),
            'signing secrets in the public key fields' => $secrets('rk')
                + $publicFields('whsec_' . str_repeat('5e5e', 8), 'whsec_' . str_repeat('6f6f', 8)),
            'public and secret key in one field' => $secrets('rk') + $publicFields(
                $value('pk', 'test', 'ee55') . ' ' . $value('sk', 'test', '3c3c'),
                $value('pk', 'live', 'ff66') . ' ' . $value('sk', 'live', '4d4d')
            ),
        ];

        $cases = [];
        foreach ($saved as $name => $config) {
            $cases["$name, test mode"] = [true, $config];
            $cases["$name, live mode"] = [false, $config];
        }

        return $cases;
    }

    /**
     * @dataProvider savedCredentialsProvider
     */
    public function testTheCheckoutConfigHoldsNoSecret(bool $testMode, array $saved): void
    {
        $this->setupStore();
        $this->paymentMethod->method('getConfigData')->willReturnCallback(function ($field) use ($testMode, $saved) {
            return $field === 'test_mode' ? $testMode : ($saved[$field] ?? null);
        });
        $logged = '';
        $this->logger->method('warning')->willReturnCallback(function ($message, array $context = []) use (&$logged) {
            $logged .= $message . json_encode($context);
        });

        $config = $this->configProvider->getConfig();
        $encoded = json_encode($config);

        $this->assertArrayHasKey(Paystack::CODE, $config['payment']);
        $secrets = array_values($this->configProvider->getSecretKeyArray());
        foreach ($saved as $value) {
            foreach (explode(' ', $value) as $part) {
                if (strpos($part, 'pk_') !== 0) {
                    $secrets[] = $part;
                }
            }
        }
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
            $this->assertStringNotContainsString($secret, $logged);
        }
    }
}
