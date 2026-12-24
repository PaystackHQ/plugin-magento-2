<?php

namespace Pstk\Paystack\Test\Unit\Fixture;

use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\MethodInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Pstk\Paystack\Gateway\PaystackApiClient;

/**
 * A real API client apart from its calls to Paystack, so an order's mode comes from the config
 * of each store.
 */
trait ClientWithStoreModes
{
    /**
     * @return array<string, array{0: string|null, 1: bool, 2: string, 3: bool}> The order's store
     *     id, the current store's test mode, the charge's domain and whether it settles. Store 3
     *     is in the other mode from the current store.
     */
    public static function orderStoreModeProvider(): array
    {
        return [
            'live order, current store in test mode' => ['3', true, 'test', false],
            'test order, current store in live mode' => ['3', false, 'test', true],
            'deleted store view, test charge' => [null, true, 'test', false],
            'deleted store view, live charge' => [null, true, 'live', true],
        ];
    }

    /**
     * @return PaystackApiClient|MockObject
     */
    private function clientWithStoreModes(bool $isCurrentInTestMode): PaystackApiClient
    {
        $method = $this->createMock(MethodInterface::class);
        $method->method('getConfigData')->willReturnCallback(
            function ($field, $storeId = null) use ($isCurrentInTestMode) {
                if ($field !== 'test_mode') {
                    return null;
                }

                return $storeId === null ? $isCurrentInTestMode : !$isCurrentInTestMode;
            }
        );
        $helper = $this->createMock(PaymentHelper::class);
        $helper->method('getMethodInstance')->willReturn($method);

        return $this->getMockBuilder(PaystackApiClient::class)
            ->setConstructorArgs([$helper])
            ->onlyMethods([
                'initializeTransaction',
                'verifyTransaction',
                'lookUpTransaction',
                'verifyWebhookSignature',
                'logTransactionSuccess',
            ])
            ->getMock();
    }
}
