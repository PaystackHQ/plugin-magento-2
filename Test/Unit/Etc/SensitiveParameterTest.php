<?php

namespace Pstk\Paystack\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Block\System\Config\Form\Field\KeyNotice;
use Pstk\Paystack\Gateway\HttpTransport;
use Pstk\Paystack\Gateway\RestrictedKey\KeyFormat;
use Pstk\Paystack\Gateway\RestrictedKey\PermissionChecker;
use Pstk\Paystack\Gateway\WebhookSignatureVerifier;
use Pstk\Paystack\Model\Config\Backend\ApiKey;
use Pstk\Paystack\Model\Config\Backend\Credential;
use Pstk\Paystack\Model\Config\Backend\WebhookSecret;
use Pstk\Paystack\Observer\RecheckSavedKey;

/**
 * Keeps keys and secrets out of stack traces.
 */
class SensitiveParameterTest extends TestCase
{
    private const NAMESPACE_PREFIX = 'Pstk\\Paystack\\';

    /** Top-level directories that hold no module code; dot directories are skipped too */
    private const NOT_MODULE_CODE = [
        'Test',
        'dev',
        'dev-ee',
        'dev-repro',
        'docs',
        'marketplace',
        'vendor',
        'graphify-out',
        'node_modules',
    ];

    /** Parameters whose name matches but which carry nothing secret */
    private const NOT_SECRET = [
        'Gateway\\PaystackApiClient::logTransactionSuccess:publicKey',
        'Gateway\\Validator\\TransactionValidator::isIntegral:value',
        'Model\\PaymentSettlement::appendHistoryComment:reasonKey',
        'Model\\PaymentSettlement::historyMarker:reasonKey',
        'Model\\PaymentSettlement::writeHistory:reasonKey',
        'Model\\WebhookOrderResolver::parseId:value',
        'Plugin\\EncryptedFieldPaths::afterGetFieldPathsByAttribute:attributeValue',
    ];

    private const SECRET_PARAMETERS = [
        HttpTransport::class => ['send:key'],
        PermissionChecker::class => ['check:key', 'probe:key'],
        WebhookSignatureVerifier::class => [
            'verify:signingSecret',
            'verify:apiKey',
            'verifyWithSigningSecret:signingSecret',
        ],
        KeyFormat::class => [
            'isRestrictedKey:value',
            'hasRestrictedPrefix:value',
            'mode:value',
            'isPublicKey:value',
            'isPublicKeyShape:value',
            'containsSecret:value',
            'isWebhookSecret:value',
            'isSecretKey:value',
        ],
        Credential::class => ['validateNew:value'],
        ApiKey::class => ['validateNew:value', 'refusalReason:value', 'checkPermissions:value'],
        WebhookSecret::class => ['validateNew:value'],
        KeyNotice::class => [
            'problems:values',
            'unreadable:values',
            'placeMessages:problemValues',
            'placeMessages:defaultValues',
            'accountMessages:values',
            'accountMessages:defaultValues',
            'labels:fieldValues',
        ],
        RecheckSavedKey::class => ['recheck:postedValues'],
    ];

    /**
     * @return string[] Every class, interface and trait of the module
     */
    private static function classes(): array
    {
        $root = dirname(__DIR__, 3);
        $classes = [];
        foreach (new \FilesystemIterator($root) as $entry) {
            $name = $entry->getFilename();
            if (!$entry->isDir() || $name[0] === '.' || in_array($name, self::NOT_MODULE_CODE, true)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $name, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if ($file->getExtension() === 'php') {
                    $relative = substr($file->getPathname(), strlen($root) + 1, -4);
                    $classes[] = self::NAMESPACE_PREFIX . str_replace('/', '\\', $relative);
                }
            }
        }

        return $classes;
    }

    public function testEveryKeySecretOrValueParameterIsSensitive(): void
    {
        $exposed = [];
        $marked = [];
        foreach (self::classes() as $class) {
            $this->assertTrue(class_exists($class) || interface_exists($class) || trait_exists($class), $class);
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    if (!preg_match('/key|secret|value/i', $parameter->getName())) {
                        continue;
                    }
                    $name = $method->getName() . ':' . $parameter->getName();
                    if ($parameter->getAttributes(\SensitiveParameter::class)) {
                        $marked[] = $class . '::' . $name;
                    } else {
                        $exposed[] = substr($class, strlen(self::NAMESPACE_PREFIX)) . '::' . $name;
                    }
                }
            }
        }

        // Compared whole, so an exception that no longer applies fails too.
        $this->assertEqualsCanonicalizing(self::NOT_SECRET, $exposed);

        // Catches a listed parameter renamed to something the name sweep would miss.
        $expected = [];
        foreach (self::SECRET_PARAMETERS as $class => $parameters) {
            foreach ($parameters as $name) {
                $expected[] = $class . '::' . $name;
            }
        }
        $this->assertEqualsCanonicalizing($expected, $marked);
    }
}
