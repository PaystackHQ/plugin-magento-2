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
use Pstk\Paystack\Model\Config\Backend\WebhookSecret;
use Pstk\Paystack\Test\Unit\Fixture\WebhookSigning;

class WebhookSecretTest extends TestCase
{
    private const USE_DEFAULT_NOTICE =
        'No new values were saved. In the admin, any "Use Default" or "Use system value" box you ticked '
        . 'was still applied.';

    /** @var MockObject|ScopeConfigInterface */
    private $config;

    /** @var MockObject|EncryptorInterface */
    private $encryptor;

    /** @var WebhookSecret */
    private $model;

    protected function setUp(): void
    {
        $this->config = $this->createMock(ScopeConfigInterface::class);
        $this->encryptor = $this->createMock(EncryptorInterface::class);
        $this->model = new WebhookSecret(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->config,
            $this->createMock(TypeListInterface::class),
            $this->encryptor
        );
        $this->model->setPath('payment/pstk_paystack/test_webhook_secret');
    }

    private function expectEncrypted(string $plaintext): void
    {
        $this->encryptor->expects($this->once())
            ->method('encrypt')
            ->with($plaintext)
            ->willReturn('encrypted');
    }

    public function testValidSecretIsEncrypted(): void
    {
        $this->expectEncrypted(WebhookSigning::secret());
        $this->model->setValue(WebhookSigning::secret());

        $this->model->beforeSave();

        $this->assertSame('encrypted', $this->model->getValue());
        $this->assertTrue($this->model->isSaveAllowed());
    }

    public function testSurroundingWhitespaceIsTrimmedBeforeEncryption(): void
    {
        $this->expectEncrypted(WebhookSigning::secret());
        $this->model->setValue('  ' . WebhookSigning::secret() . "\n");

        $this->model->beforeSave();

        $this->assertSame('encrypted', $this->model->getValue());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidValueProvider(): array
    {
        return [
            'wrong prefix' => [WebhookSigning::secretKey()],
            'too short' => ['whsec_' . 'ab12cd34ef56gh7'],
            'inner space' => ['whsec_' . str_repeat('ab12', 4) . ' ' . str_repeat('ab12', 4)],
            'zero' => ['0'],
            'asterisks before text' => ['******x'],
            'asterisks after text' => ['x******'],
        ];
    }

    /**
     * @dataProvider invalidValueProvider
     */
    public function testInvalidNewValueIsRefusedWithoutBeingEchoed(string $value): void
    {
        $this->encryptor->expects($this->never())->method('encrypt');
        $this->model->setValue($value);

        try {
            $this->model->beforeSave();
            $this->fail('Expected the value to be refused.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('whsec_', $e->getMessage());
            $this->assertStringContainsString(
                'Developers > API configuration > Webhook signing secret',
                $e->getMessage()
            );
            $this->assertStringContainsString(self::USE_DEFAULT_NOTICE, $e->getMessage());
            if (strlen($value) > 1) {
                $this->assertStringNotContainsString($value, $e->getMessage());
            }
        }
    }

    public function testPartlyMaskedSecretIsRefusedAskingForTheUnmaskedOne(): void
    {
        $this->encryptor->expects($this->never())->method('encrypt');
        $this->model->setValue('whsec_' . 'ab12' . str_repeat('*', 20) . 'cd34');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('full, unmasked secret');

        $this->model->beforeSave();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function obscuredValueProvider(): array
    {
        return [
            'obscured' => ['******'],
            'obscured and padded' => ['****** '],
            'one asterisk' => ['*'],
            'three asterisks' => ['***'],
            'many asterisks' => [str_repeat('*', 70)],
        ];
    }

    /**
     * @dataProvider obscuredValueProvider
     */
    public function testObscuredValueKeepsTheSavedSecret(string $value): void
    {
        $this->encryptor->expects($this->never())->method('encrypt');
        $this->model->setValue($value);

        $this->model->beforeSave();

        $this->assertFalse($this->model->isSaveAllowed());
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function clearedValueProvider(): array
    {
        return ['empty' => [''], 'whitespace only' => ["  \t"], 'null' => [null]];
    }

    /**
     * @dataProvider clearedValueProvider
     */
    public function testEmptyValueClearsTheSecret(?string $value): void
    {
        $this->encryptor->expects($this->never())->method('encrypt');
        $this->model->setData('value', $value);

        $this->model->beforeSave();

        $this->assertSame('', $this->model->getValue());
        $this->assertTrue($this->model->isSaveAllowed());
    }

    public function testArrayValueIsRefused(): void
    {
        $this->encryptor->expects($this->never())->method('encrypt');
        $this->model->setData('value', [WebhookSigning::secret()]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::USE_DEFAULT_NOTICE);

        $this->model->beforeSave();
    }

    /**
     * app:config:import resubmits the effective value of a locked field.
     */
    public function testUnchangedValueIsAcceptedEvenWhenMalformed(): void
    {
        $this->config->method('getValue')->willReturn(' locked-but-malformed ');
        $this->expectEncrypted('locked-but-malformed');
        $this->model->setValue('locked-but-malformed');

        $this->model->beforeSave();

        $this->assertTrue($this->model->isSaveAllowed());
    }

    public function testReplacingASavedSecretWithAMalformedOneIsRefused(): void
    {
        $this->config->method('getValue')->willReturn(WebhookSigning::secret());
        $this->encryptor->expects($this->never())->method('encrypt');
        $this->model->setValue('whsec_' . 'short');

        $this->expectException(LocalizedException::class);

        $this->model->beforeSave();
    }

    public function testNonScalarRefusalDoesNotEchoTheValue(): void
    {
        $this->model->setData('value', [WebhookSigning::secret()]);

        try {
            $this->model->beforeSave();
            $this->fail('Expected the value to be refused.');
        } catch (LocalizedException $e) {
            $this->assertStringNotContainsString(WebhookSigning::secret(), $e->getMessage());
        }
    }
}
