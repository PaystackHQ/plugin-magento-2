<?php

namespace Pstk\Paystack\Test\Unit\Fixture;

use Magento\Checkout\Model\Session as CheckoutSession;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * The magic calls a controller makes on the checkout session around core's failure page.
 */
trait StubsFailurePageSession
{
    /** @var MockObject|FailurePage */
    private $failurePage;

    /** @var string[] Every value written to the failure page message */
    private $failureWrites = [];

    /** @var int|null Set, as after placing an order: the failure page needs both ids */
    private $lastQuoteId = 1;

    /** @var int|null */
    private $lastOrderId = 1;

    /**
     * @param MockObject|CheckoutSession $session
     * @param callable|null $alsoCalled Given the name of every magic call
     */
    private function stubFailurePageSession(MockObject $session, ?callable $alsoCalled = null): void
    {
        $this->failurePage = $this->createMock(FailurePage::class);
        $session->method('__call')->willReturnCallback(
            function (string $name, array $args) use ($alsoCalled) {
                if ($alsoCalled !== null) {
                    $alsoCalled($name);
                }
                if ($name === 'getLastQuoteId') {
                    return $this->lastQuoteId;
                }
                if ($name === 'getLastOrderId') {
                    return $this->lastOrderId;
                }
                if ($name === 'setErrorMessage') {
                    $this->failureWrites[] = $args[0];
                    // An empty string only clears an earlier message.
                    if ($args[0] !== '') {
                        $this->failurePage->setErrorMessage($args[0]);
                    }
                }
            }
        );
    }
}
