<?php

namespace Pstk\Paystack\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Block\System\Config\Form\Field\KeyNotice;
use Pstk\Paystack\Observer\RecheckSavedKey;

class KeyNoticeConfigTest extends TestCase
{
    private function load(string $file): \SimpleXMLElement
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/' . $file);
        $this->assertNotFalse($xml, $file . ' must parse');

        return $xml;
    }

    private function fields(): array
    {
        $fields = [];
        foreach ($this->load('adminhtml/system.xml')->xpath('//group[@id="pstk_paystack"]/field') as $field) {
            $fields[(string) $field['id']] = $field;
        }

        return $fields;
    }

    public function testNoticeFieldSortsFirstAndIsShownWhereTheKeysAre(): void
    {
        $fields = $this->fields();
        $notice = $fields['key_notice'];

        $this->assertSame(KeyNotice::class, (string) $notice->frontend_model);
        $this->assertSame('label', (string) $notice['type']);
        foreach (['showInDefault', 'showInWebsite', 'showInStore'] as $flag) {
            $this->assertSame((string) $fields['test_secret_key'][$flag], (string) $notice[$flag], $flag);
        }
        foreach ($fields as $id => $field) {
            if ($id !== 'key_notice') {
                $this->assertLessThan((float) $field['sortOrder'], (float) $notice['sortOrder'], $id);
            }
        }
    }

    public function testNoticeUsesTheFieldsOwnLabels(): void
    {
        $fields = $this->fields();
        $labels = (new \ReflectionClass(KeyNotice::class))->getConstant('LABELS');

        $this->assertCount(6, $labels);
        foreach ($labels as $id => $label) {
            $this->assertSame((string) $fields[$id]->label, $label);
        }
    }

    public function testSavedKeyIsRecheckedAfterAnAdminSave(): void
    {
        $observers = $this->load('adminhtml/events.xml')
            ->xpath('//event[@name="admin_system_config_save"]/observer');

        $this->assertCount(1, $observers);
        $this->assertSame(RecheckSavedKey::class, (string) $observers[0]['instance']);
    }

    public function testModuleLoadsAfterTheConfigModule(): void
    {
        $this->assertCount(1, $this->load('module.xml')->xpath('//sequence/module[@name="Magento_Config"]'));
    }
}
