<?php

namespace Pstk\Paystack\Test\Unit\Plugin;

use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Config\Model\Config\ScopeDefiner;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Data;
use Magento\Config\Model\Config\Structure\Element\FlyweightFactory;
use Magento\Config\Model\Config\Structure\Element\Iterator\Tab;
use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Model\Config\Backend\ApiKey;
use Pstk\Paystack\Model\Config\Backend\WebhookSecret;
use Pstk\Paystack\Plugin\EncryptedFieldPaths;

class EncryptedFieldPathsTest extends TestCase
{
    private const CORE_PATH = 'payment/pstk_paystack/test_secret_key';

    private const OWN_PATH = 'payment/pstk_paystack/test_webhook_secret';

    /** @var EncryptedFieldPaths */
    private $plugin;

    /** @var Structure */
    private $structure;

    protected function setUp(): void
    {
        $this->structure = $this->createStructure([
            'test_secret_key' => ['id' => 'test_secret_key', 'backend_model' => Encrypted::class],
            'test_webhook_secret' => ['id' => 'test_webhook_secret', 'backend_model' => WebhookSecret::class],
            'title' => ['id' => 'title'],
        ]);
        $this->plugin = new EncryptedFieldPaths();
    }

    /**
     * @param array<string, array<string, string>> $fields Fields of the pstk_paystack group
     */
    private function createStructure(array $fields): Structure
    {
        $data = $this->createMock(Data::class);
        $data->method('get')->willReturn(['sections' => ['payment' => ['id' => 'payment', 'children' => [
            'pstk_paystack' => ['id' => 'pstk_paystack', 'children' => $fields],
        ]]]]);

        return new Structure(
            $data,
            $this->createMock(Tab::class),
            $this->createMock(FlyweightFactory::class),
            $this->createMock(ScopeDefiner::class)
        );
    }

    private function lookUp(string $attributeName, $attributeValue, array $result): array
    {
        return $this->plugin->afterGetFieldPathsByAttribute(
            $this->structure,
            $result,
            $attributeName,
            $attributeValue
        );
    }

    public function testEncryptedLookupIncludesOwnBackendModels(): void
    {
        $core = $this->structure->getFieldPathsByAttribute('backend_model', Encrypted::class);
        $this->assertSame([self::CORE_PATH], $core);

        $this->assertSame(
            [self::CORE_PATH, self::OWN_PATH],
            $this->lookUp('backend_model', Encrypted::class, $core)
        );
    }

    public function testEncryptedLookupIncludesKeyFields(): void
    {
        $this->structure = $this->createStructure([
            'test_secret_key' => ['id' => 'test_secret_key', 'backend_model' => ApiKey::class],
            'test_webhook_secret' => ['id' => 'test_webhook_secret', 'backend_model' => WebhookSecret::class],
        ]);

        $this->assertSame([self::CORE_PATH, self::OWN_PATH], $this->lookUp('backend_model', Encrypted::class, []));
    }

    public function testLeadingBackslashIsTolerated(): void
    {
        $this->assertSame([self::OWN_PATH], $this->lookUp('backend_model', '\\' . Encrypted::class, []));
    }

    public function testPathsAreNotDuplicated(): void
    {
        $this->assertSame([self::OWN_PATH], $this->lookUp('backend_model', Encrypted::class, [self::OWN_PATH]));
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function unrelatedLookupProvider(): array
    {
        return [
            'other attribute' => ['source_model', Encrypted::class],
            'other model' => ['backend_model', WebhookSecret::class],
            'non-string value' => ['backend_model', null],
        ];
    }

    /**
     * @dataProvider unrelatedLookupProvider
     */
    public function testUnrelatedLookupIsUntouched(string $attributeName, $attributeValue): void
    {
        $paths = [3 => 'kept', 5 => 'kept'];

        $this->assertSame($paths, $this->lookUp($attributeName, $attributeValue, $paths));
    }

    public function testEveryEncryptedSubclassInSystemXmlIsFoundByTheEncryptedLookup(): void
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/adminhtml/system.xml');
        $this->assertNotFalse($xml, 'adminhtml/system.xml must parse');

        $fields = [];
        $subclassPaths = [];
        foreach ($xml->xpath('//group[@id="pstk_paystack"]/field') as $field) {
            $id = (string) $field['id'];
            $fields[$id] = ['id' => $id];

            $backendModel = (string) $field->backend_model;
            if ($backendModel === '') {
                continue;
            }

            $this->assertTrue(class_exists($backendModel), $backendModel);
            $fields[$id]['backend_model'] = $backendModel;
            if (is_subclass_of($backendModel, Encrypted::class)) {
                $subclassPaths[] = 'payment/pstk_paystack/' . $id;
            }
        }
        $this->assertNotEmpty($subclassPaths);

        $structure = $this->createStructure($fields);
        $found = $this->plugin->afterGetFieldPathsByAttribute(
            $structure,
            $structure->getFieldPathsByAttribute('backend_model', Encrypted::class),
            'backend_model',
            Encrypted::class
        );

        $this->assertSame([], array_values(array_diff($subclassPaths, $found)));
    }
}
