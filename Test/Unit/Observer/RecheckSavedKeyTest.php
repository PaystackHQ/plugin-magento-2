<?php

namespace Pstk\Paystack\Test\Unit\Observer;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Model\Context;
use Magento\Framework\ObjectManager\Code\Generator\Proxy;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Pstk\Paystack\Gateway\HttpTransport;
use Pstk\Paystack\Gateway\RestrictedKey\PermissionChecker;
use Pstk\Paystack\Model\Config\Backend\ApiKey;
use Pstk\Paystack\Observer\RecheckSavedKey;

class RecheckSavedKeyTest extends TestCase
{
    private const PREFIX = 'payment/pstk_paystack/';

    private const TEST_PREFACE = 'Your settings were saved, but check the test key. ';

    /** @var array<string, array<string, string>> By "scope:code" */
    private $values = [];

    /** @var MockObject|PermissionChecker */
    private $checker;

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    /** @var ManagerInterface */
    private $messages;

    /** @var LoggerInterface */
    private $logger;

    /** @var string[] Website codes of the store */
    private $websites = ['base', 'shop'];

    /** @var array<int, string> */
    private $warnings = [];

    /** @var array<int, array{0: string, 1: string}> Level and line */
    private $logged = [];

    /** @var RecheckSavedKey */
    private $observer;

    protected function setUp(): void
    {
        $this->values = ['default:' => ['active' => '1', 'test_mode' => '1', 'test_secret_key' => self::rk('test')]];
        $this->checker = $this->createMock(PermissionChecker::class);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(function ($path, $scope = 'default', $code = null) {
            return $this->values[$scope . ':' . $code][substr($path, strlen(self::PREFIX))] ?? null;
        });

        $messages = $this->createMock(ManagerInterface::class);
        $messages->method('addWarningMessage')->willReturnCallback(function ($message) use ($messages) {
            $this->warnings[] = $message;

            return $messages;
        });
        foreach (['addErrorMessage', 'addSuccessMessage', 'addNoticeMessage', 'addError', 'addWarning'] as $method) {
            $messages->expects($this->never())->method($method);
        }

        $logger = $this->createMock(LoggerInterface::class);
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
            $logger->method($level)->willReturnCallback(function (...$arguments) use ($level) {
                $this->logged[] = [$level, $arguments[0]];
                // No context array: it could carry a key into the log.
                $this->assertSame([], $arguments[1] ?? []);
            });
        }

        $this->scopeConfig = $scopeConfig;
        $this->messages = $messages;
        $this->logger = $logger;
        $this->observer = $this->createObserver($this->checker);
    }

    private function createObserver(PermissionChecker $checker): RecheckSavedKey
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturnCallback(function () {
            return array_map(function (string $code) {
                $website = $this->createMock(WebsiteInterface::class);
                $website->method('getCode')->willReturn($code);

                return $website;
            }, $this->websites);
        });

        return new RecheckSavedKey($this->scopeConfig, $checker, $this->messages, $this->logger, $storeManager);
    }

    private static function rk(string $mode, string $tail = 'DefaultDefault01'): string
    {
        return 'rk_' . $mode . '_' . $tail;
    }

    private static function verdict(string $code, array $overrides = []): array
    {
        return $overrides + [
            'code' => $code,
            'missing' => [],
            'refused' => [],
            'reason' => null,
            'detail' => null,
            'unchecked' => null,
            'probes' => 'transactions:read:200',
        ];
    }

    private static function configData(array $overrides = [], array $fields = []): array
    {
        return $overrides + [
            'section' => 'payment',
            'website' => null,
            'store' => null,
            'groups' => ['pstk_paystack' => ['fields' => $fields + ['title' => ['value' => 'Paystack']]]],
        ];
    }

    /**
     * Built as the event manager builds it.
     */
    private function save(array $configData): void
    {
        $event = new Event(['configData' => $configData]);
        $observer = new Observer();
        $observer->setData(['event' => $event, 'configData' => $configData]);

        $this->observer->execute($observer);

        $seen = implode('', $this->warnings) . json_encode($this->logged);
        foreach ($this->values as $values) {
            foreach ($values as $value) {
                if (strlen($value) > 8) {
                    $this->assertStringNotContainsString(substr($value, -10), $seen);
                }
            }
        }
    }

    private function expectCheckOf(string $key, ?array $verdict = null): void
    {
        $this->checker->expects($this->once())->method('check')->with($key)
            ->willReturn($verdict ?? self::verdict(PermissionChecker::OK));
    }

    private function expectNoCheck(): void
    {
        $this->checker->expects($this->never())->method('check');
    }

    public static function unrelatedSaveProvider(): array
    {
        return [
            'another section' => [self::configData(['section' => 'sales'])],
            'no section' => [self::configData(['section' => null])],
            'no Paystack group' => [self::configData(['groups' => ['checkmo' => ['fields' => []]]])],
            'no groups' => [self::configData(['groups' => null])],
            'a store view' => [self::configData(['store' => '1'])],
            'nothing posted' => [[]],
        ];
    }

    /**
     * @dataProvider unrelatedSaveProvider
     */
    public function testAnUnrelatedSaveMakesNoCheck(array $configData): void
    {
        $this->values['stores:1'] = $this->values['default:'];
        $this->expectNoCheck();

        $this->save($configData);

        $this->assertSame([], $this->warnings);
        $this->assertSame([], $this->logged);
    }

    public static function keptFieldProvider(): array
    {
        return [
            'not posted' => [[]],
            'untouched' => [['test_secret_key' => ['value' => '******']]],
            'padded asterisks' => [['test_secret_key' => ['value' => ' *** ']]],
            'use default' => [['test_secret_key' => ['inherit' => '1']]],
            'use default with a value' => [['test_secret_key' => ['inherit' => '1', 'value' => 'typed']]],
            'only the other mode entered' => [['live_secret_key' => ['value' => 'typed']]],
        ];
    }

    /**
     * @dataProvider keptFieldProvider
     */
    public function testAKeyKeptBySaveIsChecked(array $fields): void
    {
        $this->expectCheckOf(self::rk('test'));

        $this->save(self::configData([], $fields));

        $this->assertSame([], $this->warnings);
        $this->assertSame(
            [['info', 'Paystack saved key re-check (test): ok transactions:read:200']],
            $this->logged
        );
    }

    /**
     * The checker Magento proxies for the key field and the one it gives the observer are one shared instance.
     */
    private function saveThroughTheKeyField(string $entered, string $savedBefore): void
    {
        $sent = [];
        $transport = $this->createMock(HttpTransport::class);
        $transport->method('send')->willReturnCallback(function ($method, $path, $key) use (&$sent) {
            $sent[] = $key;
            if ($method === 'POST') {
                return self::answer(404, 'Sorry, this feature is no longer available.');
            }

            return strpos($path, '/transaction?') === 0
                ? self::answer(200, 'ok')
                : self::answer(403, PermissionChecker::SCOPE_DENIED_MESSAGE);
        });
        $shared = new PermissionChecker($transport);
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        // The generated proxy names its subject with a leading backslash, which Magento trims.
        $objectManager->method('get')->willReturnCallback(function ($type) use ($shared) {
            $this->assertSame(PermissionChecker::class, ltrim($type, '\\'));

            return $shared;
        });
        $objectManager->expects($this->never())->method('create');

        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn($savedBefore);
        $context = $this->createMock(Context::class);
        $context->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));
        $field = new ApiKey(
            $context,
            $this->createMock(Registry::class),
            $config,
            $this->createMock(TypeListInterface::class),
            $this->createMock(EncryptorInterface::class),
            self::proxy($objectManager)
        );
        $field->setPath(self::PREFIX . 'test_secret_key');
        $field->setValue($entered);
        $field->beforeSave();
        $this->assertCount($entered === $savedBefore ? 0 : 13, $sent);

        $this->values['default:']['test_secret_key'] = $entered;
        $this->observer = $this->createObserver($shared);
        $this->save(self::configData([], ['test_secret_key' => ['value' => $entered]]));

        $this->assertSame(array_fill(0, 13, $entered), $sent);
        $this->assertSame([], $this->warnings);
        $this->assertCount(1, $this->logged);
        $this->assertStringStartsWith(
            'Paystack saved key re-check (test): ok transactions:read:200,',
            $this->logged[0][1]
        );
    }

    private static function answer(int $status, string $message): array
    {
        return ['status' => $status, 'body' => json_encode(['message' => $message]), 'error' => null, 'errno' => 0];
    }

    /**
     * The proxy class Magento generates for the checker.
     */
    private static function proxy(ObjectManagerInterface $objectManager): PermissionChecker
    {
        $class = PermissionChecker::class . '\\Proxy';
        if (!class_exists($class, false)) {
            $generator = new Proxy(PermissionChecker::class, $class);
            eval((new \ReflectionMethod($generator, '_generateCode'))->invoke($generator));
        }

        return new $class($objectManager);
    }

    public function testANewKeyIsProbedOncePerSave(): void
    {
        $this->saveThroughTheKeyField(self::rk('test', 'EnteredEntered01'), self::rk('test'));
    }

    public function testARetypedKeyIsCheckedAfterTheSave(): void
    {
        // The key field keeps an unchanged value without checking it.
        $this->saveThroughTheKeyField(self::rk('test'), self::rk('test'));
    }

    public static function switchedOffProvider(): array
    {
        return ['off' => ['0'], 'never set' => [null]];
    }

    /**
     * @dataProvider switchedOffProvider
     */
    public function testPaystackSwitchedOffEverywhereIsNotChecked(?string $active): void
    {
        foreach (['default:', 'websites:base', 'websites:shop'] as $scope) {
            $this->values[$scope]['active'] = $active;
        }
        $this->expectNoCheck();

        $this->save(self::configData());

        $this->assertSame([], $this->warnings);
        $this->assertSame([], $this->logged);
    }

    public function testADefaultSaveIsCheckedWhenOnlyOneWebsiteHasPaystackOn(): void
    {
        $this->values['default:']['active'] = '0';
        $this->values['websites:base'] = ['active' => '0'];
        $this->values['websites:shop'] = ['active' => '1'];
        $this->expectCheckOf(self::rk('test'));

        $this->save(self::configData());
    }

    public function testAWebsiteSaveFollowsThatWebsitesSwitchWhenItIsOff(): void
    {
        $this->values['websites:base'] = ['active' => '1'];
        $this->values['websites:shop'] = ['active' => '0', 'test_mode' => '1', 'test_secret_key' => self::rk('test')];
        $this->expectNoCheck();

        $this->save(self::configData(['website' => 'shop']));
    }

    public function testAWebsiteSaveFollowsThatWebsitesSwitchWhenItIsOn(): void
    {
        $this->values['default:']['active'] = '0';
        $this->values['websites:shop'] = [
            'active' => '1',
            'test_mode' => '1',
            'test_secret_key' => self::rk('test', 'WebsiteWebsite01'),
        ];
        $this->expectCheckOf(self::rk('test', 'WebsiteWebsite01'));

        $this->save(self::configData(['website' => 'shop']));
    }

    public function testTheLiveKeyIsCheckedOutsideTestMode(): void
    {
        $this->values['default:'] = [
            'active' => '1',
            'test_mode' => '0',
            'test_secret_key' => self::rk('test'),
            'live_secret_key' => self::rk('live'),
        ];
        $this->expectCheckOf(self::rk('live'), self::verdict(PermissionChecker::INVALID_KEY));

        // What was posted for the test key says nothing about which key is active.
        $this->save(self::configData([], ['test_secret_key' => ['value' => 'typed']]));

        $this->assertStringStartsWith('Your settings were saved, but check the live key. ', $this->warnings[0]);
        $this->assertStringStartsWith('Paystack saved key re-check (live): ', $this->logged[0][1]);
    }

    public function testAWebsiteSaveChecksThatWebsitesKeyAndMode(): void
    {
        $this->values['websites:2'] = [
            'active' => '1',
            'test_mode' => '0',
            'live_secret_key' => self::rk('live', 'WebsiteWebsite01'),
        ];
        $this->expectCheckOf(self::rk('live', 'WebsiteWebsite01'));

        $this->save(self::configData(['website' => '2']));
    }

    public static function uncheckedKeyProvider(): array
    {
        return [
            'secret key' => ['sk_' . 'test_' . 'DefaultDefault01'],
            'none' => [''],
            'public key' => ['pk_' . 'test_' . 'DefaultDefault01'],
            'malformed restricted key' => ['rk_' . 'test_' . "bad\r\nheader-injection-0001"],
        ];
    }

    /**
     * @dataProvider uncheckedKeyProvider
     */
    public function testOnlyASavedRestrictedKeyIsChecked(string $key): void
    {
        $this->values['default:']['test_secret_key'] = $key;
        $this->expectNoCheck();

        $this->save(self::configData());

        $this->assertSame([], $this->warnings);
        $this->assertSame([], $this->logged);
    }

    public static function provenProblemProvider(): array
    {
        return [
            'invalid' => [
                self::verdict(PermissionChecker::INVALID_KEY),
                'Paystack did not accept the saved restricted key. It may have expired or been deleted, or restricted '
                . 'keys may not be enabled on your Paystack account. Payments will fail until a working key is saved.',
            ],
            'missing' => [
                self::verdict(PermissionChecker::MISSING_SCOPE, ['missing' => ['Transactions write']]),
                'The saved restricted key is missing a permission the store needs: Transactions write. Add it in your '
                . 'Paystack Dashboard.',
            ],
            'missing and refused' => [
                self::verdict(
                    PermissionChecker::MISSING_SCOPE,
                    ['missing' => ['Transactions write'], 'refused' => ['Transfers', 'Payouts']]
                ),
                'The saved restricted key is missing a permission the store needs: Transactions write. It also has '
                . 'permissions it must not have: Transfers, Payouts. Add the first and remove the second in your '
                . 'Paystack Dashboard.',
            ],
            'refused' => [
                self::verdict(PermissionChecker::SENSITIVE_SCOPE, ['refused' => ['Transfers']]),
                'The saved restricted key has permissions it must not have: Transfers. Remove them in your Paystack '
                . 'Dashboard. Give the key only Transactions read and Transactions write.',
            ],
        ];
    }

    /**
     * @dataProvider provenProblemProvider
     */
    public function testAProvenProblemAddsOneWarning(array $verdict, string $expected): void
    {
        $this->expectCheckOf(self::rk('test'), $verdict);

        $this->save(self::configData());

        $this->assertSame([self::TEST_PREFACE . $expected], $this->warnings);
        $this->assertSame(
            [['info', 'Paystack saved key re-check (test): ' . $verdict['code'] . ' transactions:read:200']],
            $this->logged
        );
    }

    public static function unprovenProvider(): array
    {
        return [
            'transient' => [PermissionChecker::REASON_TRANSIENT, 'info'],
            'blocked' => [PermissionChecker::REASON_BLOCKED, 'info'],
            'slow' => [PermissionChecker::REASON_SLOW, 'info'],
            'unreachable' => [PermissionChecker::REASON_UNREACHABLE, 'info'],
            'fault on this server' => [PermissionChecker::REASON_ERROR, 'error'],
        ];
    }

    /**
     * @dataProvider unprovenProvider
     */
    public function testAnUnverifiableKeyIsOnlyLogged(string $reason, string $level): void
    {
        $this->expectCheckOf(self::rk('test'), self::verdict(
            PermissionChecker::UNVERIFIABLE,
            ['reason' => $reason, 'probes' => 'transactions:read:503', 'detail' => 'status:503']
        ));

        $this->save(self::configData());

        $this->assertSame([], $this->warnings);
        $this->assertSame(
            [[$level, 'Paystack saved key re-check (test): unverifiable transactions:read:503 status:503']],
            $this->logged
        );
    }

    public function testAVerdictWithoutACodeAddsNoWarning(): void
    {
        $this->expectCheckOf(self::rk('test'), []);

        $this->save(self::configData());

        $this->assertSame([], $this->warnings);
        $this->assertSame([['info', 'Paystack saved key re-check (test): none']], $this->logged);
    }

    public static function failureProvider(): array
    {
        return [
            'exception' => [new \RuntimeException('boom ' . self::rk('test'))],
            'error' => [new \TypeError('boom ' . self::rk('test'))],
        ];
    }

    /**
     * @dataProvider failureProvider
     */
    public function testAFailureNeverReachesTheSaveAndLogsOnlyWhereItHappened(\Throwable $failure): void
    {
        $this->checker->method('check')->willThrowException($failure);

        $this->save(self::configData());

        $this->assertSame([], $this->warnings);
        $this->assertSame([[
            'error',
            sprintf(
                'Paystack saved key re-check failed: %s at %s:%d',
                get_class($failure),
                basename($failure->getFile()),
                $failure->getLine()
            ),
        ]], $this->logged);
    }
}
