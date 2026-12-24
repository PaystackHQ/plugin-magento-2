<?php

namespace Pstk\Paystack\Test\Unit\Block\System\Config\Form\Field;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Escaper;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Pstk\Paystack\Block\System\Config\Form\Field\KeyNotice;

class KeyNoticeTest extends TestCase
{
    private const PREFIX = 'payment/pstk_paystack/';

    private const NO_SECRET =
        ' mode is on with a restricted key, but no %s is saved. Webhooks from Paystack are refused, so an order stays '
        . 'unpaid if the customer does not return to the store after paying. Copy the secret from your Paystack '
        . 'Dashboard: Developers > API configuration > Webhook signing secret.';

    private const EXPOSED =
        'The %s field holds a secret key or signing secret. This field is not protected, so treat the value as '
        . 'exposed. If the store also uses it as its key or signing secret, save a replacement first, then revoke it '
        . 'in your Paystack Dashboard and clear this field by running: %s If it is set in app/etc or by an '
        . 'environment variable, remove it there instead.';

    private const INVALID =
        'Not valid for the field it is saved in: %s. Key fields take a restricted key (rk_) and signing secret fields '
        . 'take a signing secret (whsec_), each for the matching test or live mode. Copy the full, unmasked value from '
        . 'your Paystack Dashboard and save it again.';

    private const UNREADABLE =
        'Saved but cannot be read: %s. If the encryption key of your store has changed, restore it before saving any '
        . 'payment setting, or what is stored may be erased. An empty value in app/etc/env.php or an environment '
        . 'variable can also cause this.';

    private const SECRET_KEY =
        'A secret key (sk_) is saved in: %s. It still works, but we recommend a restricted key (rk_) with only '
        . 'Transactions read and Transactions write, saved together with the webhook signing secret.';

    private const PUBLIC_KEY =
        'A public key is still saved in the %s field. The module\'s own checkout no longer needs it. If your theme or '
        . 'another extension replaces the Paystack checkout, keep it. To clear it, run: %s If it is set in app/etc or '
        . 'by an environment variable, remove it there instead.';

    private const ALL_WEBSITES = ' This value is saved for all websites, so clearing it affects every one of them.';

    private const ADVICE = ' Check that both belong to the same Paystack account, or webhooks may be refused.';

    /** @var array<string, string> */
    private $default = [];

    /** @var array<string, array<string, string>> Own values by website code */
    private $websiteValues = [];

    /** @var array<string, array{id: int, name: string}> */
    private $websites = ['base' => ['id' => 1, 'name' => 'Main Website']];

    /** @var array<string, string> Request parameters */
    private $params = [];

    /** @var array<string, string> Rows saved at the edited scope */
    private $rows = [];

    /** @var array<int, string> */
    private $logged = [];

    /** @var array<int, string> Every "scope:code" read from the configuration */
    private $scopesRead = [];

    /** @var string */
    private $html = '';

    private static function rk(string $mode, string $tail = 'DefaultDefault01'): string
    {
        return 'rk_' . $mode . '_' . $tail;
    }

    private static function sk(string $mode, string $tail = 'DefaultDefault01'): string
    {
        return 'sk_' . $mode . '_' . $tail;
    }

    private static function pk(string $mode, string $tail = 'DefaultDefault01'): string
    {
        return 'pk_' . $mode . '_' . $tail;
    }

    private static function whsec(string $tail = 'DefaultDefault01'): string
    {
        return 'whsec_' . $tail;
    }

    private function block(?\Throwable $failure = null): KeyNotice
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(function ($name) {
            return $this->params[$name] ?? null;
        });

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function ($path, $scope = 'default', $code = null) use ($failure) {
                if ($failure !== null) {
                    throw $failure;
                }
                $this->assertStringStartsWith(self::PREFIX, $path);
                $this->scopesRead[] = $scope . ':' . $code;
                $values = $this->default;
                if ($scope === 'websites') {
                    $this->assertArrayHasKey($code, $this->websites);
                    $values = array_merge($values, $this->websiteValues[$code] ?? []);
                } else {
                    $this->assertSame('default', $scope);
                }

                return $values[substr($path, strlen(self::PREFIX))] ?? null;
            }
        );

        $websites = [];
        foreach ($this->websites as $code => $data) {
            $website = $this->createMock(WebsiteInterface::class);
            $website->method('getId')->willReturn($data['id']);
            $website->method('getCode')->willReturn($code);
            $website->method('getName')->willReturn($data['name']);
            $websites[$data['id']] = $website;
        }
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturn($websites);
        // Reading a store view loads its whole configuration, and nothing there can be edited on this page.
        $storeManager->expects($this->never())->method('getStores');
        $storeManager->method('getWebsite')->willReturnCallback(function ($id) use ($websites) {
            return $websites[(int) $id];
        });

        $logger = $this->createMock(LoggerInterface::class);
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
            $logger->method($level)->willReturnCallback(function (...$arguments) use ($level) {
                $this->logged[] = $level . ' ' . json_encode($arguments);
            });
        }

        // The parent constructors need the object manager; the notice uses only what is set here.
        $block = (new \ReflectionClass(KeyNotice::class))->newInstanceWithoutConstructor();
        foreach ([
            '_request' => $request,
            '_scopeConfig' => $scopeConfig,
            '_storeManager' => $storeManager,
            '_logger' => $logger,
            '_escaper' => new Escaper(),
        ] as $property => $value) {
            (new \ReflectionProperty(KeyNotice::class, $property))->setValue($block, $value);
        }
        $rows = [];
        foreach ($this->rows as $field => $value) {
            $rows[self::PREFIX . $field] = $value;
        }
        $block->setConfigData($rows);

        return $block;
    }

    /**
     * Renders, and checks on every run that no configured value reached the page or the log.
     *
     * @return array<int, array{0: string, 1: string}> Severity and text of each message
     */
    private function notices(?\Throwable $failure = null): array
    {
        $element = $this->createMock(AbstractElement::class);
        $element->method('getHtmlId')->willReturn('payment_pstk_paystack_key_notice');

        $this->html = $this->block($failure)->render($element);

        $seen = $this->html . implode('', $this->logged);
        $configured = array_merge([$this->default, $this->rows], array_values($this->websiteValues));
        foreach ($configured as $values) {
            foreach ($values as $value) {
                if (strlen($value) > 8) {
                    $this->assertStringNotContainsString(substr($value, -10), $seen);
                }
            }
        }

        if ($this->html === '') {
            return [];
        }
        $this->assertStringStartsWith(
            '<tr id="row_payment_pstk_paystack_key_notice"><td colspan="4"><div class="messages">',
            $this->html
        );
        $this->assertStringEndsWith('</div></td></tr>', $this->html);
        $this->assertStringNotContainsString('<input', $this->html);

        preg_match_all(
            '~<div class="message message-(\w+) \1" role="(\w+)">(.*?)</div>~s',
            $this->html,
            $matches,
            PREG_SET_ORDER
        );
        $this->assertSame(substr_count($this->html, '<div') - 1, count($matches));
        $notices = [];
        foreach ($matches as [, $severity, $role, $text]) {
            $this->assertSame($severity === 'error' ? 'alert' : 'status', $role);
            $notices[] = [$severity, html_entity_decode($text, ENT_QUOTES | ENT_HTML5)];
        }

        return $notices;
    }

    private function addWebsite(string $code, int $id, string $name, array $values = []): void
    {
        $this->websites[$code] = ['id' => $id, 'name' => $name];
        $this->websiteValues[$code] = $values;
    }

    private static function command(string $field, string $scope = ''): string
    {
        return 'bin/magento config:set ' . $scope . self::PREFIX . $field . " ''";
    }

    private static function noSecret(string $mode): string
    {
        return $mode . sprintf(self::NO_SECRET, $mode . ' Webhook Signing Secret');
    }

    public static function modeProvider(): array
    {
        return ['test' => ['test', 'Test', '1'], 'live' => ['live', 'Live', '0']];
    }

    public function testNothingIsPrintedForAnUnconfiguredStore(): void
    {
        $this->assertSame([], $this->notices());
        $this->assertSame('', $this->html);
        $this->assertSame([], $this->logged);
    }

    public function testNothingIsPrintedWhenEveryValueIsInOrder(): void
    {
        $this->default = [
            'test_mode' => '1',
            'test_secret_key' => self::rk('test'),
            'test_webhook_secret' => self::whsec(),
            'live_secret_key' => self::rk('live'),
            'live_webhook_secret' => self::whsec('LiveSecretLive01'),
        ];
        $this->rows = ['test_secret_key' => 'cipher', 'test_public_key' => ''];

        $this->assertSame([], $this->notices());
        $this->assertSame('', $this->html);
    }

    /**
     * @dataProvider modeProvider
     */
    public function testARestrictedKeyWithoutASigningSecretInTheActiveMode(
        string $mode,
        string $name,
        string $flag
    ): void {
        $this->default = ['test_mode' => $flag, $mode . '_secret_key' => self::rk($mode)];

        $this->assertSame([['error', self::noSecret($name)]], $this->notices());
    }

    /**
     * @dataProvider modeProvider
     */
    public function testARestrictedKeyWithoutASigningSecretInTheOtherModeIsNotReported(
        string $mode,
        string $name,
        string $flag
    ): void {
        $this->default = ['test_mode' => $flag === '1' ? '0' : '1', $mode . '_secret_key' => self::rk($mode)];

        $this->assertSame([], $this->notices());
    }

    /**
     * @dataProvider modeProvider
     */
    public function testASavedSecretKeyNamesItsField(string $mode, string $name): void
    {
        $this->default = [$mode . '_secret_key' => self::sk($mode)];

        $this->assertSame(
            [['notice', sprintf(self::SECRET_KEY, $name . ' Restricted Key')]],
            $this->notices()
        );
    }

    public function testBothSavedSecretKeysAreNamedInOneMessage(): void
    {
        $this->default = ['test_secret_key' => self::sk('test'), 'live_secret_key' => self::sk('live')];

        $this->assertSame(
            [['notice', sprintf(self::SECRET_KEY, 'Test Restricted Key, Live Restricted Key')]],
            $this->notices()
        );
    }

    public static function invalidValueProvider(): array
    {
        return [
            'live key in the test field' => ['test_secret_key', self::rk('live'), 'Test Restricted Key'],
            'test key in the live field' => ['live_secret_key', self::rk('test'), 'Live Restricted Key'],
            'secret key of the wrong mode' => ['test_secret_key', self::sk('live'), 'Test Restricted Key'],
            'secret key with no mode' => ['test_secret_key', 'sk_' . 'somethingelse0001', 'Test Restricted Key'],
            'public key' => ['live_secret_key', self::pk('live'), 'Live Restricted Key'],
            'short restricted key' => ['test_secret_key', 'rk_' . 'test_' . 'short', 'Test Restricted Key'],
            'unreadable bytes' => ['test_secret_key', "\x01\x02garbagegarbage", 'Test Restricted Key'],
            'key as signing secret' => ['test_webhook_secret', self::rk('test'), 'Test Webhook Signing Secret'],
            'masked signing secret' => [
                'live_webhook_secret',
                'whsec_' . 'abcdefgh********',
                'Live Webhook Signing Secret',
            ],
        ];
    }

    /**
     * @dataProvider invalidValueProvider
     */
    public function testAValueThatDoesNotFitItsField(string $field, string $value, string $label): void
    {
        $this->default = ['test_mode' => '1', 'test_webhook_secret' => self::whsec()];
        $this->default[$field] = $value;

        $this->assertSame([['error', sprintf(self::INVALID, $label)]], $this->notices());
    }

    public function testAStoredValueThatReadsAsEmpty(): void
    {
        $this->rows = ['test_secret_key' => 'ciphertext-of-a-key', 'live_webhook_secret' => 'ciphertext-of-a-secret'];

        $this->assertSame(
            [['error', sprintf(self::UNREADABLE, 'Test Restricted Key, Live Webhook Signing Secret')]],
            $this->notices()
        );
    }

    public function testAStoredValueThatReadsAsEmptyAtAWebsite(): void
    {
        $this->params = ['website' => '1'];
        $this->rows = ['live_secret_key' => 'ciphertext-of-a-key'];

        $this->assertSame([['error', sprintf(self::UNREADABLE, 'Live Restricted Key')]], $this->notices());
    }

    /**
     * @dataProvider modeProvider
     */
    public function testASecretInAPublicKeyField(string $mode, string $name): void
    {
        $field = $mode . '_public_key';
        foreach ([self::sk($mode), self::rk($mode), self::whsec(), 'key: ' . self::sk($mode)] as $value) {
            $this->default = [$field => $value];

            $this->assertSame(
                [['error', sprintf(self::EXPOSED, $name . ' Public Key', self::command($field))]],
                $this->notices()
            );
        }
    }

    /**
     * @dataProvider modeProvider
     */
    public function testASavedPublicKey(string $mode, string $name): void
    {
        $field = $mode . '_public_key';
        $this->default = [$field => ' ' . self::pk($mode) . ' '];

        $this->assertSame(
            [['notice', sprintf(self::PUBLIC_KEY, $name . ' Public Key', self::command($field))]],
            $this->notices()
        );
    }

    public function testEveryNoticeInOrderOfUrgency(): void
    {
        $this->default = [
            'test_mode' => '1',
            'test_secret_key' => self::rk('test'),
            'live_secret_key' => self::sk('live'),
            'live_webhook_secret' => 'not-a-signing-secret',
            'test_public_key' => self::sk('test', 'ExposedExposed01'),
            'live_public_key' => self::pk('live'),
        ];
        $this->addWebsite('shop', 2, 'Shop', [
            'test_mode' => '0',
            'live_secret_key' => self::rk('live', 'ShopShopShopShop1'),
        ]);

        $this->assertSame([
            ['error', sprintf(self::EXPOSED, 'Test Public Key', self::command('test_public_key'))],
            ['error', self::noSecret('Test')],
            ['error', sprintf(self::INVALID, 'Live Webhook Signing Secret')],
            [
                'warning',
                'These websites have their own live mode key but use the default webhook signing secret: "Shop".'
                . self::ADVICE,
            ],
            ['notice', sprintf(self::SECRET_KEY, 'Live Restricted Key')],
            ['notice', sprintf(self::PUBLIC_KEY, 'Live Public Key', self::command('live_public_key'))],
        ], $this->notices());
    }

    public function testAnUnreadableSigningSecretIsNotAlsoReportedAsMissing(): void
    {
        $this->default = ['test_mode' => '1', 'test_secret_key' => self::rk('test'), 'test_webhook_secret' => ''];
        $this->rows = ['test_webhook_secret' => 'ciphertext-of-a-secret'];
        $this->addWebsite('shop', 2, 'Shop');
        $this->addWebsite('outlet', 3, 'Outlet', ['test_secret_key' => self::rk('test', 'OutletOutletOut1')]);

        $this->assertSame(
            [['error', sprintf(self::UNREADABLE, 'Test Webhook Signing Secret')]],
            $this->notices()
        );
    }

    public function testAnUnreadableKeyInOneModeAndAMissingSecretInTheOther(): void
    {
        $this->default = ['test_mode' => '1', 'test_secret_key' => self::rk('test')];
        $this->rows = ['live_secret_key' => 'ciphertext-of-a-key'];

        $this->assertSame([
            ['error', self::noSecret('Test')],
            ['error', sprintf(self::UNREADABLE, 'Live Restricted Key')],
        ], $this->notices());
    }

    public function testTheDefaultIsNotReportedWhereEveryWebsiteHasItsOwnSigningSecret(): void
    {
        $this->default = ['test_mode' => '1', 'test_secret_key' => self::rk('test')];
        $this->websiteValues['base'] = ['test_webhook_secret' => self::whsec('BaseBaseBaseBase1')];
        $this->addWebsite('shop', 2, 'Shop', ['test_webhook_secret' => self::whsec('ShopShopShopShop1')]);

        $this->assertSame([[
            'warning',
            'These websites have their own test mode webhook signing secret but use the default key: "Main Website", '
            . '"Shop".' . self::ADVICE,
        ]], $this->notices());
    }

    public function testTheDefaultIsNotReportedWhereEveryWebsiteUsesTheOtherMode(): void
    {
        $this->default = ['test_mode' => '1', 'test_secret_key' => self::rk('test')];
        $this->websiteValues['base'] = ['test_mode' => '0'];
        $this->addWebsite('shop', 2, 'Shop', ['test_mode' => '0']);

        $this->assertSame([], $this->notices());
    }

    public function testWebsitesLackingTheOtherModesSecretDoNotReportTheDefaultsMode(): void
    {
        $this->default = [
            'test_mode' => '1',
            'test_secret_key' => self::rk('test'),
            'live_secret_key' => self::rk('live'),
        ];
        $this->websiteValues['base'] = ['test_mode' => '0'];
        $this->addWebsite('shop', 2, 'Shop', ['test_mode' => '0']);

        $this->assertSame([
            ['error', 'Website "Main Website": ' . self::noSecret('Live')],
            ['error', 'Website "Shop": ' . self::noSecret('Live')],
        ], $this->notices());
    }

    public function testOneWebsiteWithoutASigningSecretKeepsTheDefaultsReport(): void
    {
        $this->default = ['test_mode' => '1', 'test_secret_key' => self::rk('test')];
        // Its own key and secret; the website added below goes without.
        $this->websiteValues['base'] = [
            'test_secret_key' => self::rk('test', 'BaseBaseBaseBase1'),
            'test_webhook_secret' => self::whsec('BaseBaseBaseBase1'),
        ];
        $this->addWebsite('shop', 2, 'Shop');

        $this->assertSame([['error', self::noSecret('Test')]], $this->notices());
    }

    public function testAWebsiteWithItsOwnKeyAndNoSecretIsReportedWithTheDefault(): void
    {
        $this->default = ['test_mode' => '1', 'test_secret_key' => self::rk('test')];
        $this->websiteValues['base'] = ['test_webhook_secret' => self::whsec('BaseBaseBaseBase1')];
        $this->addWebsite('shop', 2, 'Shop', ['test_secret_key' => self::rk('test', 'ShopShopShopShop1')]);

        $this->assertSame([
            ['error', self::noSecret('Test')],
            ['error', 'Website "Shop": ' . self::noSecret('Test')],
            [
                'warning',
                'These websites have their own test mode webhook signing secret but use the default key: '
                . '"Main Website".' . self::ADVICE,
            ],
        ], $this->notices());
    }

    public function testInvalidValuesRankAfterTheMissingSecretAndBeforeTheAccountWarning(): void
    {
        $this->default = [
            'test_mode' => '1',
            'test_secret_key' => self::rk('test'),
            'live_secret_key' => self::rk('test', 'WrongModeWrong01'),
        ];
        $this->addWebsite('shop', 2, 'Shop', ['test_webhook_secret' => self::whsec('ShopShopShopShop1')]);

        $this->assertSame([
            ['error', self::noSecret('Test')],
            ['error', sprintf(self::INVALID, 'Live Restricted Key')],
            [
                'warning',
                'These websites have their own test mode webhook signing secret but use the default key: "Shop".'
                . self::ADVICE,
            ],
        ], $this->notices());
    }

    public function testAProblemEveryWebsiteInheritsIsReportedOnce(): void
    {
        $this->default = [
            'test_mode' => '1',
            'test_secret_key' => self::rk('test'),
            'live_secret_key' => self::sk('live'),
            'test_public_key' => self::pk('test'),
        ];
        $this->addWebsite('shop', 2, 'Shop');
        // Its own rows, equal to the default's.
        $this->addWebsite('outlet', 3, 'Outlet', $this->default);

        $this->assertSame([
            ['error', self::noSecret('Test')],
            ['notice', sprintf(self::SECRET_KEY, 'Live Restricted Key')],
            ['notice', sprintf(self::PUBLIC_KEY, 'Test Public Key', self::command('test_public_key'))],
        ], $this->notices());
    }

    public function testAWebsiteUsesItsOwnTestMode(): void
    {
        $this->default = [
            'test_mode' => '1',
            'test_secret_key' => self::rk('test'),
            'test_webhook_secret' => self::whsec(),
            'live_secret_key' => self::rk('live'),
        ];
        $this->addWebsite('shop', 2, 'Shop', ['test_mode' => '0']);

        $this->assertSame([['error', 'Website "Shop": ' . self::noSecret('Live')]], $this->notices());
    }

    public function testAWebsitesOwnProblemsAreNamed(): void
    {
        $this->addWebsite('shop', 2, 'Shop', [
            'live_secret_key' => self::sk('live'),
            'test_secret_key' => self::pk('test'),
            'test_public_key' => self::whsec(),
            'live_public_key' => self::pk('live'),
        ]);

        $this->assertSame([
            ['error', 'Website "Shop": ' . sprintf(
                self::EXPOSED,
                'Test Public Key',
                self::command('test_public_key', '--scope=websites --scope-code=shop ')
            )],
            ['error', 'Website "Shop": ' . sprintf(self::INVALID, 'Test Restricted Key')],
            ['notice', 'Website "Shop": ' . sprintf(self::SECRET_KEY, 'Live Restricted Key')],
            ['notice', 'Website "Shop": ' . sprintf(
                self::PUBLIC_KEY,
                'Live Public Key',
                self::command('live_public_key', '--scope=websites --scope-code=shop ')
            )],
        ], $this->notices());
    }

    public function testOnlyTheDefaultAndWebsiteScopesAreRead(): void
    {
        $this->default = ['test_secret_key' => self::sk('test')];
        $this->addWebsite('shop', 2, 'Shop');

        $this->notices();
        $this->assertSame(
            ['default:', 'websites:base', 'websites:shop'],
            array_values(array_unique($this->scopesRead))
        );

        $this->scopesRead = [];
        $this->params = ['website' => '2'];
        $this->notices();
        $this->assertSame(['websites:shop', 'default:'], array_values(array_unique($this->scopesRead)));
    }

    public static function accountProvider(): array
    {
        return [
            'own key' => [
                ['test_secret_key' => self::rk('test', 'ShopShopShopShop1')],
                'These websites have their own test mode key but use the default webhook signing secret: "Shop".',
                'This website has its own test mode key but uses the default webhook signing secret.',
            ],
            'own signing secret' => [
                ['test_webhook_secret' => self::whsec('ShopShopShopShop1')],
                'These websites have their own test mode webhook signing secret but use the default key: "Shop".',
                'This website has its own test mode webhook signing secret but uses the default key.',
            ],
        ];
    }

    /**
     * @dataProvider accountProvider
     */
    public function testAWebsiteWithOnlyOneOfTheKeyAndSecretOfItsOwn(
        array $own,
        string $atDefault,
        string $atWebsite
    ): void {
        $this->default = [
            'test_mode' => '1',
            'test_secret_key' => self::rk('test'),
            'test_webhook_secret' => self::whsec(),
        ];
        $this->addWebsite('shop', 2, 'Shop', $own);

        $this->assertSame([['warning', $atDefault . self::ADVICE]], $this->notices());

        $this->params = ['website' => '2'];
        $this->assertSame([['warning', $atWebsite . self::ADVICE]], $this->notices());

        // The website that sets nothing of its own has nothing to report.
        $this->params = ['website' => '1'];
        $this->assertSame([], $this->notices());
    }

    public function testSeveralWebsitesShareOneAccountWarning(): void
    {
        $this->default = ['test_mode' => '1', 'test_webhook_secret' => self::whsec()];
        $this->addWebsite('shop', 2, 'Shop', ['test_secret_key' => self::rk('test', 'ShopShopShopShop1')]);
        $this->addWebsite('outlet', 3, 'Outlet', ['test_secret_key' => self::rk('test', 'OutletOutletOut1')]);

        $this->assertSame([[
            'warning',
            'These websites have their own test mode key but use the default webhook signing secret: "Shop", "Outlet".'
            . self::ADVICE,
        ]], $this->notices());
    }

    public static function consistentWebsiteProvider(): array
    {
        $key = self::rk('test', 'ShopShopShopShop1');
        $secret = self::whsec('ShopShopShopShop1');

        return [
            'both of its own' => [['test_secret_key' => $key, 'test_webhook_secret' => $secret]],
            'own rows equal to the default' => [
                ['test_secret_key' => self::rk('test'), 'test_webhook_secret' => self::whsec()],
            ],
            'own key in the inactive mode only' => [['live_secret_key' => self::rk('live', 'ShopShopShopShop1')]],
            'key removed' => [['test_secret_key' => '']],
        ];
    }

    /**
     * @dataProvider consistentWebsiteProvider
     */
    public function testAWebsiteThatIsNotAProblem(array $own): void
    {
        $this->default = [
            'test_mode' => '1',
            'test_secret_key' => self::rk('test'),
            'test_webhook_secret' => self::whsec(),
        ];
        $this->addWebsite('shop', 2, 'Shop', $own);

        $this->assertSame([], $this->notices());
    }

    public function testASecretKeyWithNoSigningSecretAnywhereNeedsNoAccountWarning(): void
    {
        $this->default = ['test_mode' => '1', 'test_secret_key' => self::sk('test')];
        $this->addWebsite('shop', 2, 'Shop', ['test_secret_key' => self::sk('test', 'ShopShopShopShop1')]);

        $this->assertSame([
            ['notice', sprintf(self::SECRET_KEY, 'Test Restricted Key')],
            ['notice', 'Website "Shop": ' . sprintf(self::SECRET_KEY, 'Test Restricted Key')],
        ], $this->notices());
    }

    public function testAWebsiteWithoutKeysIsSkipped(): void
    {
        $this->default = ['test_mode' => '1', 'test_webhook_secret' => self::whsec()];
        $this->addWebsite('shop', 2, 'Shop', ['test_webhook_secret' => self::whsec('ShopShopShopShop1')]);

        $this->assertSame([], $this->notices());
    }

    public function testEditingAWebsiteReadsItsValuesWithoutNamingIt(): void
    {
        $this->params = ['website' => '2'];
        $this->default = ['test_mode' => '1', 'test_webhook_secret' => self::whsec()];
        $this->addWebsite('shop', 2, 'Shop', [
            'test_mode' => '0',
            'live_secret_key' => self::rk('live'),
            'test_public_key' => self::pk('test'),
        ]);
        // Another website's problems belong to its own page.
        $this->addWebsite('outlet', 3, 'Outlet', ['test_secret_key' => self::pk('test')]);

        $this->assertSame([
            ['error', self::noSecret('Live')],
            ['notice', sprintf(
                self::PUBLIC_KEY,
                'Test Public Key',
                self::command('test_public_key', '--scope=websites --scope-code=shop ')
            )],
        ], $this->notices());
    }

    public function testAWebsiteShowingTheDefaultsPublicValueIsClearedAtTheDefault(): void
    {
        $this->params = ['website' => '1'];
        $this->default = ['test_public_key' => self::sk('test'), 'live_public_key' => self::pk('live')];

        $this->assertSame([
            ['error', sprintf(self::EXPOSED, 'Test Public Key', self::command('test_public_key')) . self::ALL_WEBSITES],
            [
                'notice',
                sprintf(self::PUBLIC_KEY, 'Live Public Key', self::command('live_public_key')) . self::ALL_WEBSITES,
            ],
        ], $this->notices());
    }

    public function testABlankPublicKeyFieldIsNotReportedAsASavedKey(): void
    {
        $this->default = ['test_public_key' => "  \n", 'live_public_key' => ' '];

        $this->assertSame([], $this->notices());
    }

    public function testADefaultPublicValueSavedWithSpacesIsStillClearedAtTheDefault(): void
    {
        $this->params = ['website' => '1'];
        $this->default = [
            'test_public_key' => ' ' . self::sk('test') . "\n",
            'live_public_key' => ' ' . self::pk('live') . ' ',
        ];

        $this->assertSame([
            ['error', sprintf(self::EXPOSED, 'Test Public Key', self::command('test_public_key')) . self::ALL_WEBSITES],
            [
                'notice',
                sprintf(self::PUBLIC_KEY, 'Live Public Key', self::command('live_public_key')) . self::ALL_WEBSITES,
            ],
        ], $this->notices());
    }

    public function testAWebsitesOwnPublicValueIsClearedForThatWebsiteAlone(): void
    {
        $this->params = ['website' => '1'];
        $this->default = ['test_public_key' => self::pk('test'), 'live_public_key' => ''];
        $this->websiteValues['base'] = [
            'test_public_key' => self::sk('test'),
            'live_public_key' => self::pk('live'),
        ];
        $scope = '--scope=websites --scope-code=base ';

        $this->assertSame([
            ['error', sprintf(self::EXPOSED, 'Test Public Key', self::command('test_public_key', $scope))],
            ['notice', sprintf(self::PUBLIC_KEY, 'Live Public Key', self::command('live_public_key', $scope))],
        ], $this->notices());
    }

    public function testNothingIsPrintedPerStoreView(): void
    {
        $this->params = ['website' => '1', 'store' => '1'];
        $this->default = ['test_secret_key' => self::sk('test')];

        $this->assertSame([], $this->notices());
        $this->assertSame('', $this->html);
    }

    public function testNamesFromAdminInputAreEscaped(): void
    {
        $this->addWebsite('shop', 2, '<script>alert("1")</script>', [
            'test_mode' => '1',
            'test_secret_key' => self::rk('test'),
        ]);
        $this->default = ['test_webhook_secret' => ''];

        $notices = $this->notices();

        $this->assertStringNotContainsString('<script', $this->html);
        $this->assertStringContainsString('&lt;script&gt;', $this->html);
        $this->assertSame(
            [['error', 'Website "<script>alert("1")</script>": ' . self::noSecret('Test')]],
            $notices
        );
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
    public function testAFailurePrintsNothingAndLogsOnlyWhereItHappened(\Throwable $failure): void
    {
        $this->default = ['test_secret_key' => self::rk('test')];

        $this->assertSame([], $this->notices($failure));
        $this->assertSame('', $this->html);
        $this->assertSame(
            ['error ' . json_encode([sprintf(
                'Paystack settings notice failed: %s at %s:%d',
                get_class($failure),
                basename($failure->getFile()),
                $failure->getLine()
            ), []])],
            $this->logged
        );
        $this->assertStringNotContainsString('boom', $this->logged[0]);
    }
}
