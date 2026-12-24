<?php

namespace Pstk\Paystack\Test\Unit\Etc;

use Magento\Config\Model\Config\Backend\Encrypted;
use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Gateway\HttpTransport;
use Pstk\Paystack\Gateway\RestrictedKey\PermissionChecker;
use Pstk\Paystack\Gateway\WebhookSignatureVerifier;
use Pstk\Paystack\Model\Config\Backend\ApiKey;
use Pstk\Paystack\Model\Config\Backend\WebhookSecret;
use Pstk\Paystack\Plugin\EncryptedFieldPaths;

class CredentialConfigTest extends TestCase
{
    private function load(string $file): \SimpleXMLElement
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/' . $file);
        $this->assertNotFalse($xml, $file . ' must parse');

        return $xml;
    }

    private function element(\SimpleXMLElement $xml, string $xpath): \SimpleXMLElement
    {
        $found = $xml->xpath($xpath);
        $this->assertCount(1, $found, $xpath);

        return $found[0];
    }

    private function systemField(string $id): \SimpleXMLElement
    {
        return $this->element(
            $this->load('adminhtml/system.xml'),
            '//group[@id="pstk_paystack"]/field[@id="' . $id . '"]'
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function modeProvider(): array
    {
        return ['test' => ['test'], 'live' => ['live']];
    }

    /**
     * @dataProvider modeProvider
     */
    public function testSigningSecretFieldIsObscuredValidatedAndScopedLikeTheKey(string $mode): void
    {
        $secret = $this->systemField($mode . '_webhook_secret');
        $key = $this->systemField($mode . '_secret_key');

        $this->assertSame('obscure', (string) $secret['type']);
        $this->assertSame(WebhookSecret::class, (string) $secret->backend_model);
        foreach (['showInDefault', 'showInWebsite', 'showInStore'] as $flag) {
            $this->assertSame((string) $key[$flag], (string) $secret[$flag], $flag);
        }
    }

    /**
     * @dataProvider modeProvider
     */
    public function testSigningSecretIsDecryptedByTheCoreModel(string $mode): void
    {
        $field = $this->element($this->load('config.xml'), '/config/default/payment/pstk_paystack/' . $mode . '_webhook_secret');

        $this->assertSame(Encrypted::class, (string) $field['backend_model']);
    }

    public function testSigningSecretPathsAreSensitive(): void
    {
        $items = $this->load('di.xml')->xpath(
            '//type[@name="Magento\Config\Model\Config\TypePool"]/arguments/argument[@name="sensitive"]/item'
        );
        $sensitive = [];
        foreach ($items as $item) {
            $sensitive[(string) $item['name']] = (string) $item;
        }

        $this->assertSame([
            'payment/pstk_paystack/test_webhook_secret' => '1',
            'payment/pstk_paystack/live_webhook_secret' => '1',
        ], $sensitive);
    }

    /**
     * @dataProvider modeProvider
     */
    public function testFieldLabelsNameTheirOwnMode(string $mode): void
    {
        $labels = [
            'secret_key' => 'Restricted Key',
            'public_key' => 'Public Key',
            'webhook_secret' => 'Webhook Signing Secret',
        ];

        foreach ($labels as $suffix => $label) {
            $field = $this->systemField($mode . '_' . $suffix);
            $this->assertSame(ucfirst($mode) . ' ' . $label, (string) $field->label);
        }
    }

    public function testApiClientIsGivenTheSignatureVerifier(): void
    {
        $argument = $this->element(
            $this->load('di.xml'),
            '//type[@name="Pstk\Paystack\Gateway\PaystackApiClient"]/arguments/argument[@name="signatureVerifier"]'
        );

        $this->assertSame('object', (string) $argument->attributes('xsi', true)['type']);
        $this->assertSame(WebhookSignatureVerifier::class, trim((string) $argument));
    }

    public function testEveryDiArgumentForOwnClassesIsAConstructorParameter(): void
    {
        $arguments = $this->load('di.xml')->xpath('//type[starts-with(@name, "Pstk\\")]/arguments/argument');
        $this->assertNotEmpty($arguments);

        foreach ($arguments as $argument) {
            $class = (string) $argument->xpath('../..')[0]['name'];
            $constructor = (new \ReflectionClass($class))->getConstructor();
            $parameters = [];
            foreach ($constructor ? $constructor->getParameters() : [] as $parameter) {
                $parameters[] = $parameter->getName();
            }

            $this->assertContains((string) $argument['name'], $parameters, $class);
        }
    }

    /**
     * @dataProvider modeProvider
     */
    public function testSigningSecretCommentNamesItsOwnModeAndAccount(string $mode): void
    {
        $field = $this->systemField($mode . '_webhook_secret');
        $comment = (string) $field->comment;
        $otherMode = $mode === 'test' ? 'live' : 'test';

        $this->assertStringContainsString($mode . ' secret', $comment);
        $this->assertStringNotContainsString($otherMode . ' secret', $comment);
        $this->assertStringContainsString('same Paystack account', $comment);
    }

    /**
     * @dataProvider modeProvider
     */
    public function testKeyFieldIsObscuredAndValidated(string $mode): void
    {
        $field = $this->systemField($mode . '_secret_key');

        $this->assertSame('obscure', (string) $field['type']);
        $this->assertSame('label comment', (string) $field['translate']);
        $this->assertSame(ApiKey::class, (string) $field->backend_model);
        $this->assertSame(
            'Starts with rk_' . $mode . '_. Create it in your Paystack Dashboard: Developers > API configuration > '
            . 'Restricted API keys. Give it only Transactions read and Transactions write. A restricted key also '
            . 'needs the webhook signing secret below, or webhooks will be refused. A secret key (sk_) saved '
            . 'earlier keeps working, but cannot be entered again once it is replaced, cleared or set to Use '
            . 'Default. If you set an expiry date, replace the key before then or payments will stop.',
            (string) $field->comment
        );
    }

    /**
     * @dataProvider modeProvider
     */
    public function testKeyIsDecryptedByTheCoreModel(string $mode): void
    {
        $field = $this->element($this->load('config.xml'), '/config/default/payment/pstk_paystack/' . $mode . '_secret_key');

        $this->assertSame(Encrypted::class, (string) $field['backend_model']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function diArgumentProvider(): array
    {
        return [
            'proxied checker' => [ApiKey::class, 'permissionChecker', PermissionChecker::class . '\\Proxy'],
            'transport' => ['Pstk\\Paystack\\Gateway\\PaystackApiClient', 'transport', HttpTransport::class],
        ];
    }

    /**
     * @dataProvider diArgumentProvider
     */
    public function testDiSuppliesTheCollaborator(string $type, string $name, string $expected): void
    {
        $argument = $this->element(
            $this->load('di.xml'),
            '//type[@name="' . $type . '"]/arguments/argument[@name="' . $name . '"]'
        );

        $this->assertSame('object', (string) $argument->attributes('xsi', true)['type']);
        $this->assertSame($expected, trim((string) $argument));
    }

    /**
     * @dataProvider modeProvider
     */
    public function testPublicKeyFieldStaysDeclaredButHiddenInEveryScope(string $mode): void
    {
        // Declared, so config:set scripts that still pass a public key keep working.
        $field = $this->systemField($mode . '_public_key');

        foreach (['showInDefault', 'showInWebsite', 'showInStore'] as $flag) {
            $this->assertSame('0', (string) $field[$flag], $flag);
        }
    }

    public function testCspAllowsNoUsageTrackerHost(): void
    {
        $hosts = [];
        foreach ($this->load('csp_whitelist.xml')->policies->policy as $policy) {
            foreach ($policy->values->value as $value) {
                $hosts[(string) $policy['id']][] = (string) $value;
            }
        }

        $this->assertSame([
            'script-src' => ['js.paystack.co'],
            'connect-src' => ['api.paystack.co', 'js.paystack.co'],
            'frame-src' => ['checkout.paystack.com', 'standard.paystack.co'],
        ], $hosts);
        // The header comment lists the hosts too.
        $this->assertStringNotContainsString(
            'plugin-tracker',
            file_get_contents(__DIR__ . '/../../../etc/csp_whitelist.xml')
        );
    }

    public function testAdminAreaAddsNoDependencyInjection(): void
    {
        $this->assertCount(0, $this->load('adminhtml/di.xml')->children());
    }

    public function testFieldPathsPluginIsRegistered(): void
    {
        $plugin = $this->element(
            $this->load('di.xml'),
            '//type[@name="Magento\Config\Model\Config\Structure"]/plugin'
        );

        $this->assertSame(EncryptedFieldPaths::class, (string) $plugin['type']);
    }
}
