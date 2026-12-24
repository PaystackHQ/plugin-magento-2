<?php

namespace Pstk\Paystack\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Pstk\Paystack\Gateway\HttpTransport;
use Pstk\Paystack\Gateway\RestrictedKey\PermissionChecker;
use Pstk\Paystack\Model\Config\Backend\ApiKey;
use Pstk\Paystack\Test\Unit\Fixture\RestrictedKeys;
use Pstk\Paystack\Test\Unit\Fixture\WebhookSigning;

class ApiKeyTest extends TestCase
{
    private const NOT_SAVED =
        ' Nothing you entered in this save was kept, including other fields, so enter everything again when you '
        . 'retry. In the admin, any "Use Default" or "Use system value" box you ticked was still applied.';

    private const TRANSIENT =
        'Paystack gave an unexpected answer, so this key could not be checked. Try again in a few minutes. If it '
        . 'keeps happening, contact Paystack Support.';

    private const UNREACHABLE =
        'Paystack could not be reached, so this key could not be checked. Try again. If it keeps happening, check '
        . 'that this server can reach api.paystack.co, or contact Paystack Support.';

    private const SLOW =
        'Paystack did not answer in time, so this key could not be checked. Try again. If it keeps happening, '
        . 'check that this server can reach api.paystack.co, or contact Paystack Support.';

    private const ERROR =
        'This key could not be checked because of an error on this server. See var/log/system.log.';

    private const INVALID =
        'Paystack did not accept this key. Check that you copied the full, unmasked key. It may also have '
        . 'expired, or restricted keys may not be enabled on your Paystack account yet.';

    /** @var MockObject|ScopeConfigInterface */
    private $config;

    /** @var MockObject|EncryptorInterface */
    private $encryptor;

    /** @var MockObject|PermissionChecker */
    private $checker;

    /** @var array<int, string> */
    private $logged = [];

    /** @var array<int, string> The level of each entry in $logged */
    private $levels = [];

    /** @var ApiKey */
    private $model;

    protected function setUp(): void
    {
        $this->config = $this->createMock(ScopeConfigInterface::class);
        $this->encryptor = $this->createMock(EncryptorInterface::class);
        $this->checker = $this->createMock(PermissionChecker::class);
        $this->model = $this->createModel($this->checker);
    }

    private function createModel(PermissionChecker $checker): ApiKey
    {
        $logger = $this->createMock(LoggerInterface::class);
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
            $logger->method($level)->willReturnCallback(function (...$arguments) use ($level) {
                $this->levels[] = $level;
                $this->logged[] = json_encode($arguments);
            });
        }
        $context = $this->createMock(Context::class);
        $context->method('getLogger')->willReturn($logger);

        $model = new ApiKey(
            $context,
            $this->createMock(Registry::class),
            $this->config,
            $this->createMock(TypeListInterface::class),
            $this->encryptor,
            $checker
        );
        $model->setPath('payment/pstk_paystack/test_secret_key');

        return $model;
    }

    private static function verdict(string $code, array $overrides = []): array
    {
        return $overrides + [
            'code' => $code,
            'missing' => [],
            'refused' => [],
            'reason' => null,
            'probes' => 'transactions:read:200',
        ];
    }

    private function refusalOf(string $value): string
    {
        $this->encryptor->expects($this->never())->method('encrypt');
        $this->model->setValue($value);

        try {
            $this->model->beforeSave();
        } catch (LocalizedException $e) {
            $message = $e->getMessage();
            $this->assertStringEndsWith(self::NOT_SAVED, $message);
            $this->assertNull($e->getPrevious());
            if (strlen(trim($value)) > 8) {
                $this->assertStringNotContainsString(trim($value), $message);
                $this->assertStringNotContainsString(trim($value), implode('', $this->logged));
            }

            return substr($message, 0, -strlen(self::NOT_SAVED));
        }
        $this->fail('Expected the key to be refused.');
    }

    private function assertAccepted(string $value): void
    {
        $this->checker->expects($this->once())->method('check')->with($value)
            ->willReturn(self::verdict(PermissionChecker::OK));
        $this->encryptor->expects($this->once())->method('encrypt')->with($value)->willReturn('encrypted');

        $this->model->beforeSave();

        $this->assertSame('encrypted', $this->model->getValue());
        $this->assertTrue($this->model->isSaveAllowed());
        $this->assertStringNotContainsString($value, implode('', $this->logged));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function fieldProvider(): array
    {
        return [
            'test' => ['payment/pstk_paystack/test_secret_key', 'test'],
            'live' => ['payment/pstk_paystack/live_secret_key', 'live'],
            'US test' => ['payment_us/pstk_paystack/test_secret_key', 'test'],
            'GB live' => ['payment_gb/pstk_paystack/live_secret_key', 'live'],
        ];
    }

    /**
     * @dataProvider fieldProvider
     */
    public function testNewRestrictedKeyOfTheFieldsModeIsSaved(string $path, string $mode): void
    {
        $this->model->setPath($path);
        $this->model->setValue(RestrictedKeys::restricted($mode));

        $this->assertAccepted(RestrictedKeys::restricted($mode));
    }

    /**
     * @dataProvider fieldProvider
     */
    public function testRestrictedKeyOfTheOtherModeIsRefused(string $path, string $mode): void
    {
        $other = $mode === 'test' ? 'live' : 'test';
        $this->checker->expects($this->never())->method('check');
        $this->model->setPath($path);

        $this->assertSame(
            ucfirst($mode) . " key: This is a $other mode key, but this field takes a $mode mode restricted key, "
            . "which starts with "
            . "rk_{$mode}_.",
            $this->refusalOf(RestrictedKeys::restricted($other))
        );
    }

    public function testPunctuatedKeyWithSurroundingWhitespaceIsSaved(): void
    {
        $this->model->setValue("  " . RestrictedKeys::punctuated() . "\r\n");

        $this->assertAccepted(RestrictedKeys::punctuated());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function secretKeyProvider(): array
    {
        return [
            'same mode' => [RestrictedKeys::secret()],
            'other mode' => [RestrictedKeys::secret('live')],
            'padded' => [' ' . RestrictedKeys::secret() . ' '],
            'prefix only' => ['sk_' . 'x'],
        ];
    }

    /**
     * @dataProvider secretKeyProvider
     */
    public function testNewSecretKeyIsRefused(string $value): void
    {
        $this->checker->expects($this->never())->method('check');

        $this->assertSame(
            'Test key: Secret keys (sk_) can no longer be saved. Create a restricted key (rk_test_) in your Paystack '
            . 'Dashboard: Developers > API configuration > Restricted API keys. Give it only Transactions read '
            . 'and Transactions write.',
            $this->refusalOf($value)
        );
    }

    public function testChangedSecretKeyIsRefused(): void
    {
        $this->config->method('getValue')->willReturn(RestrictedKeys::secret());
        $this->checker->expects($this->never())->method('check');

        $this->assertStringStartsWith('Test key: Secret keys (sk_)', $this->refusalOf('sk_' . 'test_' . str_repeat('9f', 16)));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedProvider(): array
    {
        return [
            'zero' => ['0'],
            'word' => ['not-a-key'],
            'prefix only' => ['rk_' . 'test_'],
            'too short' => ['rk_' . 'test_' . str_repeat('a1B2', 3) . 'a1B'],
            'too long' => ['rk_' . 'test_' . str_repeat('a1B2', 64) . 'a'],
            'no mode' => ['rk_' . str_repeat('a', 32)],
            'inner space' => ['rk_' . 'test_' . str_repeat('a', 16) . ' ' . str_repeat('b', 16)],
            'inner newline' => ['rk_' . 'test_' . str_repeat('a', 16) . "\n" . str_repeat('b', 16)],
            'quoted' => ["'" . RestrictedKeys::restricted() . "'"],
            'signing secret' => [WebhookSigning::secret()],
        ];
    }

    /**
     * @dataProvider malformedProvider
     */
    public function testMalformedKeyIsRefusedWithoutACheck(string $value): void
    {
        $this->checker->expects($this->never())->method('check');

        $this->assertSame(
            'Test key: This is not a Paystack restricted key. The key for this field starts with rk_test_. Copy the full, '
            . 'unmasked key from your Paystack Dashboard: Developers > API configuration > Restricted API keys.',
            $this->refusalOf($value)
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function maskShapedProvider(): array
    {
        return [
            'asterisks' => ['rk_' . 'test_' . str_repeat('*', 32) . 'cd34'],
            'asterisks in the middle' => ['rk_' . 'test_' . 'ab12' . str_repeat('*', 12) . 'ab12cd34'],
            'dots' => ['rk_' . 'test_' . 'ab12cd34ab12' . '...' . 'cd34'],
            'one repeated character' => ['rk_' . 'test_' . str_repeat('x', 32)],
        ];
    }

    /**
     * A genuine key may look like this, so Paystack decides.
     *
     * @dataProvider maskShapedProvider
     */
    public function testMaskShapedKeyIsLeftToPaystack(string $value): void
    {
        $this->checker->expects($this->once())->method('check')->with($value)
            ->willReturn(self::verdict(PermissionChecker::INVALID_KEY));

        $this->assertSame('Test key: ' . self::INVALID, $this->refusalOf($value));
    }

    /**
     * @return array<string, array{0: array, 1: string}>
     */
    private static function verdictCases(): array
    {
        $unverifiable = function (?string $reason, ?string $unchecked = null) {
            return self::verdict(PermissionChecker::UNVERIFIABLE, ['reason' => $reason, 'unchecked' => $unchecked]);
        };

        return [
            'invalid key' => [self::verdict(PermissionChecker::INVALID_KEY), self::INVALID],
            'missing' => [
                self::verdict(PermissionChecker::MISSING_SCOPE, ['missing' => ['Transactions write']]),
                'This restricted key is missing a permission the store needs: Transactions write. Add it in your '
                . 'Paystack Dashboard, then enter the key here again and save.',
            ],
            'missing and unwanted' => [
                self::verdict(PermissionChecker::MISSING_SCOPE, [
                    'missing' => ['Transactions read', 'Transactions write'],
                    'refused' => ['Transfers'],
                ]),
                'This restricted key is missing a permission the store needs: Transactions read, Transactions '
                . 'write. It also has permissions it must not have: Transfers. Add the first and remove the second '
                . 'in your Paystack Dashboard, then enter the key here again and save.',
            ],
            'unwanted' => [
                self::verdict(PermissionChecker::SENSITIVE_SCOPE, ['refused' => ['Transfers', 'Payouts']]),
                'This restricted key has permissions it must not have: Transfers, Payouts. Remove them in your '
                . 'Paystack Dashboard, then enter the key here again and save. Give the key only Transactions read '
                . 'and Transactions write.',
            ],
            'transient' => [$unverifiable('transient', 'Transfers'), self::TRANSIENT],
            'slow' => [$unverifiable('slow', 'Transfers'), self::SLOW],
            'unreachable' => [$unverifiable('unreachable', 'Transfers'), self::UNREACHABLE],
            'blocked' => [
                $unverifiable('blocked', 'Bulk charges'),
                'Paystack gave an unexpected answer when checking the Bulk charges permission. If this key has that '
                . 'permission, remove it. If it does not, contact Paystack Support.',
            ],
            'blocked with no probe named' => [$unverifiable('blocked'), self::TRANSIENT],
            'error' => [$unverifiable('error'), self::ERROR],
            'unknown reason' => [$unverifiable('something_new'), self::TRANSIENT],
            'unknown code' => [self::verdict('something_new'), self::TRANSIENT],
            'no result' => [[], self::TRANSIENT],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array, 2: string}>
     */
    public static function verdictProvider(): array
    {
        $cases = [];
        foreach (['test' => 'Test key: ', 'live' => 'Live key: '] as $mode => $prefix) {
            foreach (self::verdictCases() as $name => [$verdict, $message]) {
                $cases[$mode . ' ' . $name] = [$mode, $verdict, $prefix . $message];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider verdictProvider
     */
    public function testAnythingButOkKeepsTheOldKey(string $mode, array $verdict, string $message): void
    {
        $this->config->method('getValue')->willReturn(RestrictedKeys::secret($mode));
        $this->checker->expects($this->once())->method('check')->willReturn($verdict);
        $this->model->setPath('payment/pstk_paystack/' . $mode . '_secret_key');

        $this->assertSame($message, $this->refusalOf(RestrictedKeys::restricted($mode)));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function formatRefusalProvider(): array
    {
        $cases = [];
        foreach (['test' => ['Test key: ', 'live'], 'live' => ['Live key: ', 'test']] as $mode => [$prefix, $other]) {
            $cases[$mode . ' secret key'] = [
                $mode,
                RestrictedKeys::secret($mode),
                $prefix . 'Secret keys (sk_) can no longer be saved. Create a restricted key (rk_' . $mode . '_) in '
                . 'your Paystack Dashboard: Developers > API configuration > Restricted API keys. Give it only '
                . 'Transactions read and Transactions write.',
            ];
            $cases[$mode . ' public key'] = [
                $mode,
                RestrictedKeys::publicKey($mode),
                $prefix . 'This is a public key. This field takes a restricted key, which starts with rk_' . $mode
                . '_.',
            ];
            $cases[$mode . ' public key of the other mode'] = [
                $mode,
                RestrictedKeys::publicKey($other),
                $prefix . 'This is a public key. This field takes a restricted key, which starts with rk_' . $mode
                . '_.',
            ];
            $cases[$mode . ' malformed'] = [
                $mode,
                'not-a-restricted-key',
                $prefix . 'This is not a Paystack restricted key. The key for this field starts with rk_' . $mode
                . '_. Copy the full, unmasked key from your Paystack Dashboard: Developers > API configuration > '
                . 'Restricted API keys.',
            ];
        }

        return $cases;
    }

    /**
     * @dataProvider formatRefusalProvider
     */
    public function testEveryFormatRefusalNamesItsField(string $mode, string $value, string $message): void
    {
        $this->checker->expects($this->never())->method('check');
        $this->model->setPath('payment/pstk_paystack/' . $mode . '_secret_key');

        $this->assertSame($message, $this->refusalOf($value));
    }

    /**
     * @return array<string, array{0: class-string<\Throwable>}>
     */
    public static function throwableProvider(): array
    {
        return ['exception' => [\RuntimeException::class], 'error while building' => [\Error::class]];
    }

    /**
     * @dataProvider throwableProvider
     */
    public function testACheckerThatThrowsRefusesWithoutExposingTheKey(string $class): void
    {
        $key = RestrictedKeys::restricted();
        $error = new $class('Bearer ' . $key);
        $this->checker->method('check')->willThrowException($error);

        $this->assertSame('Test key: ' . self::ERROR, $this->refusalOf($key));
        $this->assertSame(
            [json_encode([
                'Paystack restricted key check (test): unverifiable  ' . $class . ' at ' . basename(__FILE__) . ':'
                . $error->getLine(),
                [],
            ])],
            $this->logged
        );
        $this->assertSame(['error'], $this->levels);
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: string}>
     */
    public static function levelProvider(): array
    {
        return [
            'ok' => [PermissionChecker::OK, null, 'info'],
            'invalid key' => [PermissionChecker::INVALID_KEY, null, 'info'],
            'transient' => [PermissionChecker::UNVERIFIABLE, 'transient', 'info'],
            'slow' => [PermissionChecker::UNVERIFIABLE, 'slow', 'info'],
            'unreachable' => [PermissionChecker::UNVERIFIABLE, 'unreachable', 'info'],
            'blocked' => [PermissionChecker::UNVERIFIABLE, 'blocked', 'info'],
            'error' => [PermissionChecker::UNVERIFIABLE, 'error', 'error'],
        ];
    }

    /**
     * @dataProvider levelProvider
     */
    public function testOnlyAServerErrorIsLoggedAsAnError(string $code, ?string $reason, string $level): void
    {
        $this->checker->method('check')->willReturn(self::verdict($code, ['reason' => $reason]));
        $this->model->setValue(RestrictedKeys::restricted());

        try {
            $this->model->beforeSave();
        } catch (LocalizedException $e) {
            $this->assertNotSame(PermissionChecker::OK, $code);
        }

        $this->assertSame([$level], $this->levels);
    }

    public function testDetailIsLoggedAfterTheStatuses(): void
    {
        $this->checker->method('check')->willReturn(
            self::verdict(PermissionChecker::UNVERIFIABLE, ['reason' => 'slow', 'detail' => 'curl:28'])
        );

        $this->refusalOf(RestrictedKeys::restricted());

        $this->assertSame(
            [json_encode(['Paystack restricted key check (test): unverifiable transactions:read:200 curl:28', []])],
            $this->logged
        );
    }

    /**
     * The method picks the probe that gets the answer: the read is the first GET, the write is the POST.
     *
     * @return array<string, array{0: string, 1: string, 2: array|\Throwable, 3: string, 4: string, 5: string}>
     */
    public static function unverifiableProvider(): array
    {
        $key = RestrictedKeys::restricted();
        $thrown = new \RuntimeException('Bearer ' . $key);
        $response = function (int $status, string $body, int $errno = 0): array {
            return ['status' => $status, 'body' => $body, 'error' => null, 'errno' => $errno];
        };
        $refused = $response(403, '{"message":"Your IP address is not allowed"}');

        $cases = [
            'exception' => [
                'test',
                'GET',
                $thrown,
                'RuntimeException at ' . basename(__FILE__) . ':' . $thrown->getLine(),
                'error',
                self::ERROR,
            ],
            'curl error' => [
                'test',
                'GET',
                ['error' => 'Bearer ' . $key] + $response(0, '', 7),
                'curl:7',
                'info',
                self::UNREACHABLE,
            ],
            'status' => [
                'test',
                'GET',
                $response(500, '{"message":"' . $key . '"}'),
                'status:500',
                'info',
                self::TRANSIENT,
            ],
        ];
        foreach (['test', 'live'] as $mode) {
            $cases[$mode . ' blocked on read'] = [$mode, 'GET', $refused, 'status:403', 'info', self::TRANSIENT];
            $cases[$mode . ' blocked on write'] = [$mode, 'POST', $refused, 'status:403', 'info', self::TRANSIENT];
        }

        return $cases;
    }

    /**
     * @dataProvider unverifiableProvider
     */
    public function testDetailNeverContainsTheKey(
        string $mode,
        string $method,
        $answer,
        string $detail,
        string $level,
        string $message
    ): void {
        $key = RestrictedKeys::restricted($mode);
        $transport = $this->createMock(HttpTransport::class);
        $transport->method('send')->willReturnCallback(function (string $sent) use ($method, $answer) {
            if ($sent !== $method) {
                return ['status' => 200, 'body' => '{"status":true}', 'error' => null, 'errno' => 0];
            }
            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return $answer;
        });
        $checker = new PermissionChecker($transport);

        $this->assertSame($detail, $checker->check($key)['detail']);

        $this->model = $this->createModel($checker);
        $this->model->setPath('payment/pstk_paystack/' . $mode . '_secret_key');
        $this->assertSame(ucfirst($mode) . ' key: ' . $message, $this->refusalOf($key));
        $this->assertStringContainsString($detail, implode('', $this->logged));
        $this->assertSame([$level], $this->levels);
        $this->assertStringNotContainsString($key, implode('', $this->logged));
    }

    public function testLogCarriesOnlyTheVerdictAndStatuses(): void
    {
        $this->checker->method('check')->willReturn(self::verdict(PermissionChecker::INVALID_KEY));

        $this->refusalOf(RestrictedKeys::restricted());

        $this->assertSame(
            [json_encode(['Paystack restricted key check (test): invalid_key transactions:read:200', []])],
            $this->logged
        );
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function curlMessageProvider(): array
    {
        return [
            'no such host' => [6, self::UNREACHABLE],
            'connection refused' => [7, self::UNREACHABLE],
            'timed out' => [28, self::SLOW],
            'TLS' => [60, self::UNREACHABLE],
        ];
    }

    /**
     * @dataProvider curlMessageProvider
     */
    public function testCurlErrorReachesTheAdminAsConnectionAdvice(int $errno, string $message): void
    {
        $transport = $this->createMock(HttpTransport::class);
        $transport->method('send')
            ->willReturn(['status' => 0, 'body' => '', 'error' => 'failed', 'errno' => $errno]);
        $this->model = $this->createModel(new PermissionChecker($transport));

        $this->assertSame('Test key: ' . $message, $this->refusalOf(RestrictedKeys::restricted()));
        $this->assertSame(['info'], $this->levels);
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function untouchedProvider(): array
    {
        return [
            'obscured' => ['******'],
            'obscured and padded' => ['****** '],
            'cleared' => [''],
            'whitespace' => ['   '],
            'null' => [null],
        ];
    }

    /**
     * @dataProvider untouchedProvider
     */
    public function testUntouchedAndClearedFieldsAreNotChecked(?string $value): void
    {
        $this->config->method('getValue')->willReturn(RestrictedKeys::secret());
        $this->checker->expects($this->never())->method('check');
        $this->encryptor->expects($this->never())->method('encrypt');
        $this->model->setData('value', $value);

        $this->model->beforeSave();

        $this->assertSame(trim((string) $value), $this->model->getValue());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function savedValueProvider(): array
    {
        return [
            'secret key' => [RestrictedKeys::secret()],
            'restricted key' => [RestrictedKeys::restricted()],
            'other mode key' => [RestrictedKeys::secret('live')],
            'unrecognised value' => ['legacy-value'],
        ];
    }

    /**
     * app:config:import resubmits the effective value of a locked field.
     *
     * @dataProvider savedValueProvider
     */
    public function testResubmittedSavedValueIsKeptWithoutACheck(string $saved): void
    {
        $this->config->method('getValue')->willReturn($saved);
        $this->checker->expects($this->never())->method('check');
        $this->encryptor->expects($this->once())->method('encrypt')->with($saved)->willReturn('encrypted');
        $this->model->setValue($saved);

        $this->model->beforeSave();

        $this->assertTrue($this->model->isSaveAllowed());
    }

    public function testConstructorKeepsTheNamesMagentoPassesByName(): void
    {
        $names = array_map(function (\ReflectionParameter $parameter): string {
            return $parameter->getName();
        }, (new \ReflectionMethod(ApiKey::class, '__construct'))->getParameters());

        foreach (['config', 'resource', 'resourceCollection', 'data'] as $name) {
            $this->assertContains($name, $names);
        }
    }

    public function testArrayValueIsRefused(): void
    {
        $this->checker->expects($this->never())->method('check');
        $this->encryptor->expects($this->never())->method('encrypt');
        $this->model->setData('value', [RestrictedKeys::restricted()]);

        try {
            $this->model->beforeSave();
            $this->fail('Expected the value to be refused.');
        } catch (LocalizedException $e) {
            $this->assertStringNotContainsString(RestrictedKeys::restricted(), $e->getMessage());
            $this->assertStringEndsWith(self::NOT_SAVED, $e->getMessage());
        }
    }
}
