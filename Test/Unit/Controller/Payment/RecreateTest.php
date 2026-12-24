<?php

namespace Pstk\Paystack\Test\Unit\Controller\Payment;

use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Test\Unit\Fixture\ClientWithStoreModes;
use Pstk\Paystack\Test\Unit\Fixture\FailsAtPaystack;
use Pstk\Paystack\Test\Unit\Fixture\StubsFailurePageSession;
use PHPUnit\Framework\MockObject\MockObject;
use Pstk\Paystack\Controller\Payment\Recreate;
use Pstk\Paystack\Gateway\PaystackApiClient;
use Pstk\Paystack\Gateway\Validator\TransactionValidator;
use Pstk\Paystack\Model\PaymentSettlement;
use Pstk\Paystack\Model\Ui\ConfigProvider;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\RedirectInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Event\Manager as EventManager;
use Magento\Framework\View\Result\PageFactory;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class RecreateTest extends TestCase
{
    use ClientWithStoreModes;
    use FailsAtPaystack;
    use StubsFailurePageSession;

    /** @var MockObject|CheckoutSession */
    private $checkoutSession;

    /** @var MockObject|MessageManager */
    private $messageManager;

    /** @var MockObject|OrderRepositoryInterface */
    private $orderRepository;

    /** @var MockObject|PaystackApiClient */
    private $paystackClient;

    /** @var MockObject|PaymentSettlement */
    private $paymentSettlement;

    /** @var MockObject|EventManager */
    private $eventManager;

    /** @var MockObject|LoggerInterface */
    private $logger;

    /** @var array */
    private $params = [];

    /** @var string[] Paths redirected to */
    private $redirects = [];

    /** @var object|\Throwable|null What the repository returns; null is the session's order */
    private $stored;

    /** @var MockObject|\Magento\Quote\Api\CartRepositoryInterface */
    private $quoteRepository;

    /** @var MockObject|\Magento\Quote\Model\Quote */
    private $quote;

    /** @var array What was done to put the cart back, in order */
    private $cartCalls = [];

    /** @var float The controller's clock, in seconds */
    private $clock = 0.0;

    /** @var float[] Seconds each look-up takes, in order; none once used up */
    private $lookUpTakes = [];

    private function createController(?PaystackApiClient $client = null): Recreate
    {
        $this->checkoutSession = $this->createMock(CheckoutSession::class);
        $this->messageManager = $this->createMock(MessageManager::class);
        $this->quote = $this->createMock(\Magento\Quote\Model\Quote::class);
        foreach (['setIsActive', 'setReservedOrderId'] as $setter) {
            $this->quote->method($setter)->willReturnCallback(function ($value) use ($setter) {
                $this->cartCalls[] = [$setter, $value];

                return $this->quote;
            });
        }
        $this->quoteRepository = $this->createMock(\Magento\Quote\Api\CartRepositoryInterface::class);
        $this->quoteRepository->method('get')->willReturnCallback(function ($id) {
            $this->cartCalls[] = ['load', $id];

            return $this->quote;
        });
        $this->quoteRepository->method('save')->willReturnCallback(function ($quote) {
            $this->cartCalls[] = ['save', $quote === $this->quote];
        });
        $this->checkoutSession->method('replaceQuote')->willReturnCallback(function ($quote) {
            $this->cartCalls[] = ['replaceQuote', $quote === $this->quote];
        });
        $this->stubFailurePageSession($this->checkoutSession, function (string $name): void {
            if ($name === 'unsLastRealOrderId') {
                $this->cartCalls[] = ['unsLastRealOrderId', null];
            }
        });
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->paystackClient = $client ?? $this->createMock(PaystackApiClient::class);
        $this->paymentSettlement = $this->createMock(PaymentSettlement::class);
        $this->eventManager = $this->createMock(EventManager::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->orderRepository->method('get')->willReturnCallback(function () {
            if ($this->stored instanceof \Throwable) {
                throw $this->stored;
            }

            return $this->stored ?? $this->checkoutSession->getLastRealOrder();
        });

        $redirector = $this->createMock(RedirectInterface::class);
        $redirector->method('redirect')->willReturnCallback(function ($response, $path) {
            $this->redirects[] = $path;
        });

        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getWebsiteId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(function ($storeId = null) use ($store) {
            if ($storeId !== 2) {
                return $store;
            }
            $other = $this->createMock(\Magento\Store\Model\Store::class);
            $other->method('getWebsiteId')->willReturn(2);

            return $other;
        });

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setUrl')->willReturnSelf();

        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        $context = $this->createMock(Context::class);
        $request = $this->createMock(HttpRequest::class);
        $context->method('getRequest')->willReturn($request);
        $request->method('getParam')->willReturnCallback(function ($name) {
            return $this->params[$name] ?? null;
        });
        $context->method('getResponse')->willReturn($this->createMock(\Magento\Framework\App\ResponseInterface::class));
        $context->method('getObjectManager')->willReturn($this->createMock(\Magento\Framework\ObjectManagerInterface::class));
        $context->method('getEventManager')->willReturn($this->createMock(EventManager::class));
        $context->method('getMessageManager')->willReturn($this->messageManager);
        $context->method('getRedirect')->willReturn($redirector);
        $context->method('getActionFlag')->willReturn($this->createMock(\Magento\Framework\App\ActionFlag::class));
        $context->method('getView')->willReturn($this->createMock(\Magento\Framework\App\ViewInterface::class));
        $context->method('getUrl')->willReturn($this->createMock(\Magento\Framework\UrlInterface::class));
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);
        $context->method('getResultFactory')->willReturn(
            $this->createMock(\Magento\Framework\Controller\ResultFactory::class)
        );

        $controller = new ClockedRecreate(
            $context,
            $this->createMock(PageFactory::class),
            $this->orderRepository,
            $this->createMock(Order::class),
            $this->checkoutSession,
            $this->createMock(PaymentHelper::class),
            $this->messageManager,
            $this->createMock(ConfigProvider::class),
            $storeManager,
            $this->eventManager,
            $request,
            $this->logger,
            $this->paystackClient,
            new TransactionValidator($this->createMock(LoggerInterface::class)),
            $this->paymentSettlement,
            $this->createMock(\Pstk\Paystack\Model\WebhookOrderResolver::class),
            $this->quoteRepository
        );
        $controller->clock = function (): float {
            return $this->clock;
        };

        return $controller;
    }

    /**
     * A payment placed with this module's method, so a test can vary the order
     * state without the payment-method guard rejecting it for its own reasons.
     */
    private function paystackPayment(bool $started = true)
    {
        $payment = $this->createMock(\Magento\Sales\Model\Order\Payment::class);
        $payment->method('getMethod')->willReturn(\Pstk\Paystack\Model\Payment\Paystack::CODE);
        $payment->method('getAdditionalInformation')->willReturnMap([['paystack_inline_started', $started]]);

        return $payment;
    }

    public function testCancelsActiveOrderAndRestoresQuote(): void
    {
        $controller = $this->createController();

        $payment = $this->paystackPayment();

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getState')->willReturn(Order::STATE_NEW);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getStoreId')->willReturn(1);

        $order->expects($this->once())
            ->method('registerCancellation')
            ->with('Payment failed or cancelled')
            ->willReturn($order);
        $order->expects($this->never())->method('save');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->checkoutSession->method('getLastRealOrder')->willReturn($order);
        $this->checkoutSession->expects($this->once())->method('restoreQuote');

        $controller->execute();
    }

    public function testPendingPaymentOrderIsCancelledAndQuoteRestored(): void
    {
        $controller = $this->createController();

        $payment = $this->paystackPayment();

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getState')->willReturn(Order::STATE_PENDING_PAYMENT);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getStoreId')->willReturn(1);

        $order->expects($this->once())
            ->method('registerCancellation')
            ->with('Payment failed or cancelled')
            ->willReturn($order);
        $order->expects($this->never())->method('save');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->checkoutSession->method('getLastRealOrder')->willReturn($order);
        $this->checkoutSession->expects($this->once())->method('restoreQuote');

        $controller->execute();
    }

    public function testNonPaystackOrderIsNotCancelledAndQuoteIsNotRestored(): void
    {
        // Even a pre-payment (new/pending_payment) order must not be cancelled and
        // its quote restored by an anonymous GET if it wasn't placed with
        // Paystack — otherwise a third-party page can CSRF a shopper's pending
        // offline order (Check/Money Order, bank transfer, COD) into "canceled".
        $controller = $this->createController();

        $payment = $this->createMock(\Magento\Sales\Model\Order\Payment::class);
        $payment->method('getMethod')->willReturn('checkmo');

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getState')->willReturn(Order::STATE_NEW);
        $order->method('getPayment')->willReturn($payment);

        $order->expects($this->never())->method('registerCancellation');
        $order->expects($this->never())->method('save');
        $this->orderRepository->expects($this->never())->method('save');

        $this->checkoutSession->method('getLastRealOrder')->willReturn($order);
        $this->checkoutSession->expects($this->never())->method('restoreQuote');

        $this->failurePage->expects($this->once())->method('setErrorMessage');

        $controller->execute();
    }

    public function testProcessingOrderIsNotCancelledAndQuoteIsNotRestored(): void
    {
        $controller = $this->createController();

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getState')->willReturn(Order::STATE_PROCESSING);
        // Paystack's own method, deliberately: without it the payment-method
        // guard would reject this order too, and the test would pass whether or
        // not the state guard exists. The state is the only thing wrong here.
        $order->method('getPayment')->willReturn($this->paystackPayment());

        $order->expects($this->never())->method('registerCancellation');
        $order->expects($this->never())->method('save');
        $this->orderRepository->expects($this->never())->method('save');

        $this->checkoutSession->method('getLastRealOrder')->willReturn($order);
        $this->checkoutSession->expects($this->never())->method('restoreQuote');

        $this->failurePage->expects($this->once())->method('setErrorMessage');

        $result = $controller->execute();

        $this->assertNotNull($result);
    }

    public function testAlreadyCancelledOrderIsNotRestorable(): void
    {
        // A paid/processing order is not the only state outside the {new,
        // pending_payment} allow-list: a previously-cancelled order also falls
        // outside it. This is a behavior change from before the guard existed —
        // a second hit on an already-cancelled order used to still restore the
        // quote (silent double-restore); it now shows the "could not restart"
        // notice instead. Cancellation is never a security risk (no money moved),
        // but the guard is an allow-list, not a deny-list, on purpose: it must
        // fail closed on any state it doesn't explicitly know is pre-payment.
        $controller = $this->createController();

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getState')->willReturn(Order::STATE_CANCELED);

        $order->expects($this->never())->method('registerCancellation');
        $this->orderRepository->expects($this->never())->method('save');

        $this->checkoutSession->method('getLastRealOrder')->willReturn($order);
        $this->checkoutSession->expects($this->never())->method('restoreQuote');

        $this->failurePage->expects($this->once())->method('setErrorMessage');

        $controller->execute();
    }

    public function testNoOrderIdRedirectsToCheckoutWithoutErrorOrCancel(): void
    {
        // No last real order at all is a benign repeat hit (double-submit, back
        // button, refresh, expired session) — not an incident, so it should
        // silently restart checkout rather than land on the failure page.
        $controller = $this->createController();

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(null);

        $order->expects($this->never())->method('registerCancellation');
        $order->expects($this->never())->method('getState');
        $this->orderRepository->expects($this->never())->method('save');

        $this->checkoutSession->method('getLastRealOrder')->willReturn($order);
        $this->checkoutSession->expects($this->never())->method('restoreQuote');

        $this->failurePage->expects($this->never())->method('setErrorMessage');

        $controller->execute();
    }

    private const COULD_NOT_RESTART = 'We could not restart this payment. Please contact support if you '
        . 'believe this is an error.';

    private const OUT_OF_DATE = 'This checkout page is out of date. Please check your cart and your orders '
        . 'before paying again.';

    private const KEPT_COMMENT = 'Paystack: a payment for this order may still be going through, so the order '
        . 'was not cancelled.';

    private const KEPT_NOTICE = 'Your payment for order #000000007 may still be going through, so we have '
        . 'kept that order. If you approved or sent it, please do not pay again and wait for the confirmation '
        . 'email. If you did not, you can check out again.';

    /**
     * @return MockObject|Order
     */
    private function paystackOrder(
        string $state = Order::STATE_NEW,
        $totalPaid = null,
        int $storeId = 1,
        ?string $protectCode = 'abc123',
        array $comments = [],
        bool $started = true
    ) {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(7);
        $order->method('getEntityId')->willReturn(7);
        $order->method('getIncrementId')->willReturn('000000007');
        $order->method('getState')->willReturn($state);
        $order->method('getStatus')->willReturn('pending');
        $order->method('getTotalPaid')->willReturn($totalPaid);
        $order->method('getStoreId')->willReturn($storeId);
        $order->method('getProtectCode')->willReturn($protectCode);
        $order->method('getPayment')->willReturn($this->paystackPayment($started));
        $order->method('getQuoteId')->willReturn(42);
        $histories = [];
        foreach ($comments as $comment) {
            $history = $this->createMock(\Magento\Sales\Model\Order\Status\History::class);
            $history->method('getComment')->willReturn($comment);
            $histories[] = $history;
        }
        $order->method('getStatusHistories')->willReturn($histories);

        return $order;
    }

    /**
     * @return MockObject|Order
     */
    private function primeOrder(?MockObject $order = null)
    {
        $order = $order ?? $this->paystackOrder();
        $this->checkoutSession->method('getLastRealOrder')->willReturn($order);

        return $order;
    }

    /**
     * @return MockObject|Order
     */
    private function unmarkedOrder()
    {
        return $this->paystackOrder(Order::STATE_NEW, null, 1, 'abc123', [], false);
    }

    private function reference(int $n): string
    {
        return '000000007-' . substr(hash('sha256', "7|abc123|$n"), 0, 16);
    }

    /**
     * Paystack holds the given transactions, as verify data or a Throwable by reference
     * number, and answers that it does not know any other reference.
     *
     * @param array $answers
     * @param string[] $asked Filled with the references looked up
     */
    private function givenTransactions(array $answers, array &$asked = []): void
    {
        $known = [];
        foreach ($answers as $n => $answer) {
            $known[$this->reference($n)] = $answer;
        }
        $this->paystackClient->expects($this->never())->method('verifyTransaction');
        $this->paystackClient->method('lookUpTransaction')
            ->willReturnCallback(function (string $reference) use ($known, &$asked) {
                $asked[] = $reference;
                $this->clock += array_shift($this->lookUpTakes) ?? 0.0;
                $answer = $known[$reference] ?? new \Pstk\Paystack\Gateway\Exception\ApiException(
                    'Transaction reference not found',
                    400,
                    null,
                    'transaction_not_found'
                );
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return (object) ['data' => (object) $answer];
            });
    }

    private function collectFailureMessages(): \ArrayObject
    {
        $messages = new \ArrayObject();
        $this->failurePage->method('setErrorMessage')->willReturnCallback(function ($message) use ($messages) {
            $messages[] = $message;
        });

        return $messages;
    }

    private function collectNotices(): \ArrayObject
    {
        $notices = new \ArrayObject();
        $this->messageManager->method('addNoticeMessage')->willReturnCallback(function ($message) use ($notices) {
            $notices[] = (string) $message;
        });
        $this->messageManager->expects($this->never())->method('addErrorMessage');

        return $notices;
    }

    private function expectNothingCancelled(MockObject ...$orders): void
    {
        foreach ($orders as $order) {
            $order->expects($this->never())->method('registerCancellation');
        }
        $this->orderRepository->expects($this->never())->method('save');
        $this->checkoutSession->expects($this->never())->method('restoreQuote');
    }

    private function expectCancellation(MockObject $order): void
    {
        $order->expects($this->once())->method('registerCancellation')->with('Payment failed or cancelled');
        $this->orderRepository->expects($this->once())->method('save')->with($this->identicalTo($order));
        $this->checkoutSession->expects($this->once())->method('restoreQuote');
        $this->failurePage->expects($this->never())->method('setErrorMessage');
    }

    /** The cart is put back by hand: restoreQuote() would also fire the restore_quote event */
    private function assertCartPutBack(): void
    {
        $this->assertSame([
            ['load', 42],
            ['setIsActive', 1],
            ['setReservedOrderId', null],
            ['save', true],
            ['replaceQuote', true],
            ['unsLastRealOrderId', null],
        ], $this->cartCalls);
    }

    private function expectKept(MockObject $order): void
    {
        $order->expects($this->never())->method('registerCancellation');
        $order->expects($this->once())->method('addStatusToHistory')->with('pending', self::KEPT_COMMENT);
        $this->orderRepository->expects($this->once())->method('save')->with($this->identicalTo($order));
        $this->checkoutSession->expects($this->never())->method('restoreQuote');
    }

    private function givenRegistration(?string $reason, $order): void
    {
        $this->paymentSettlement->method('register')
            ->willReturn(['reason' => $reason, 'order' => $order, 'historyRecorded' => false]);
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function ownOrderIdProvider(): array
    {
        return ['absent' => [[]], 'empty' => [['order_id' => '']], 'matching' => [['order_id' => '7']]];
    }

    /**
     * @dataProvider ownOrderIdProvider
     */
    public function testItsOwnOrNoOrderIdCancels(array $params): void
    {
        $this->params = $params;
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'abandoned']]);
        $this->expectCancellation($order);

        $controller->execute();

        $this->assertSame(['checkout'], $this->redirects);
        $this->assertSame([''], $this->failureWrites, 'An earlier failure message is cleared');
        $this->assertSame([], $this->cartCalls);
    }

    /**
     * @return array<string, array{0: array, 1: string, 2: float|null, 3: int}>
     */
    public static function outOfDateProvider(): array
    {
        $cases = [];
        $orders = [
            'unpaid' => [Order::STATE_NEW, null],
            'paid' => [Order::STATE_PROCESSING, 5000.00],
            'cancelled' => [Order::STATE_CANCELED, null],
        ];
        foreach ($orders as $name => [$state, $paid]) {
            $cases["another order id, $name"] = [['order_id' => '8'], $state, $paid, 1];
            $cases["another website, $name"] = [[], $state, $paid, 2];
        }
        $cases['order id as an array'] = [['order_id' => ['7']], Order::STATE_NEW, null, 1];

        return $cases;
    }

    /**
     * @dataProvider outOfDateProvider
     */
    public function testAnOutOfDatePageOnlyGoesToTheCart(
        array $params,
        string $state,
        ?float $paid,
        int $storeId
    ): void {
        $this->params = $params;
        $controller = $this->createController();
        $order = $this->primeOrder($this->paystackOrder($state, $paid, $storeId));
        $this->paystackClient->expects($this->never())->method('lookUpTransaction');
        $this->expectNothingCancelled($order);
        $order->expects($this->never())->method('addStatusToHistory');
        $this->failurePage->expects($this->never())->method('setErrorMessage');
        $notices = $this->collectNotices();

        $controller->execute();

        $this->assertSame([self::OUT_OF_DATE], $notices->getArrayCopy());
        $this->assertSame(['checkout/cart'], $this->redirects);
        $this->assertSame([], $this->failureWrites);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paidRefusalProvider(): array
    {
        return ['processing' => [Order::STATE_PROCESSING], 'complete' => [Order::STATE_COMPLETE]];
    }

    /**
     * @dataProvider paidRefusalProvider
     */
    public function testAPaidOrderGoesToTheSuccessPageInsteadOfBeingRefused(string $state): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder($this->paystackOrder($state, 5000.00));
        $this->expectNothingCancelled($order);
        $this->failurePage->expects($this->never())->method('setErrorMessage');

        $controller->execute();

        $this->assertSame(['checkout/onepage/success'], $this->redirects);
        $this->assertSame([''], $this->failureWrites, 'An earlier failure message is cleared');
    }

    public function testARefusalLeavesItsMessageForTheFailurePage(): void
    {
        $controller = $this->createController();
        $this->primeOrder($this->paystackOrder(Order::STATE_HOLDED));
        $messages = $this->collectFailureMessages();
        $this->messageManager->expects($this->never())->method('addErrorMessage');

        $controller->execute();

        $this->assertSame([self::COULD_NOT_RESTART], $messages->getArrayCopy());
        $this->assertSame(['checkout/onepage/failure'], $this->redirects);
    }

    public function testASuccessfulPaymentIsSettled(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'success']]);
        $settled = $this->createMock(Order::class);
        $this->paystackClient->method('isOrderInTestMode')->willReturn(true);
        $this->paymentSettlement->expects($this->once())
            ->method('register')
            ->with($this->anything(), $this->identicalTo($order), true)
            ->willReturn(['reason' => null, 'order' => $settled, 'historyRecorded' => false]);
        $this->eventManager->expects($this->once())
            ->method('dispatch')
            ->with('paystack_payment_verify_after', ['paystack_order' => $settled]);
        $this->expectNothingCancelled($order);

        $controller->execute();

        $this->assertSame(['checkout/onepage/success'], $this->redirects);
    }

    public function testALiveModeStoreSettlesInLiveMode(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'success']]);
        $this->paystackClient->method('isOrderInTestMode')->willReturn(false);
        $this->paymentSettlement->expects($this->once())
            ->method('register')
            ->with($this->anything(), $this->identicalTo($order), false)
            ->willReturn(['reason' => null, 'order' => $order, 'historyRecorded' => false]);

        $controller->execute();
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function currentStoreModeProvider(): array
    {
        return ['current store in test mode' => [true], 'current store in live mode' => [false]];
    }

    /**
     * @dataProvider currentStoreModeProvider
     */
    public function testSettlementUsesTheModeOfTheOrdersStore(bool $isCurrentInTestMode): void
    {
        $client = $this->clientWithStoreModes($isCurrentInTestMode);
        $controller = $this->createController($client);
        $order = $this->primeOrder($this->paystackOrder(Order::STATE_NEW, null, 3));
        $client->method('lookUpTransaction')->willReturn((object) ['data' => (object) ['status' => 'success']]);
        $this->paymentSettlement->expects($this->once())
            ->method('register')
            ->with($this->anything(), $this->identicalTo($order), !$isCurrentInTestMode)
            ->willReturn(['reason' => null, 'order' => $order, 'historyRecorded' => false]);

        $controller->execute();
    }

    public function testARefusedSettlementKeepsTheOrderAndIsLogged(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'success']]);
        $this->givenRegistration(TransactionValidator::REASON_AMOUNT_MISMATCH, $order);
        $this->eventManager->expects($this->never())->method('dispatch');
        $this->expectNothingCancelled($order);
        $this->logger->expects($this->once())
            ->method('warning')
            ->with($this->anything(), $this->identicalTo([
                'order' => '000000007',
                'reference' => $this->reference(1),
                'reason' => TransactionValidator::REASON_AMOUNT_MISMATCH,
            ]));
        $messages = $this->collectFailureMessages();

        $controller->execute();

        $validator = new TransactionValidator($this->createMock(LoggerInterface::class));
        $this->assertSame(
            [$validator->customerMessage(TransactionValidator::REASON_AMOUNT_MISMATCH)],
            $messages->getArrayCopy()
        );
        $this->assertSame(['checkout/onepage/failure'], $this->redirects);
    }

    /**
     * @return array<string, array{0: \Throwable}>
     */
    public static function laterFailureProvider(): array
    {
        return ['exception' => [new \RuntimeException('database')], 'type error' => [new \TypeError('database')]];
    }

    /**
     * @dataProvider laterFailureProvider
     */
    public function testASettlementThatThrowsNeverCancels(\Throwable $failure): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'success']]);
        $this->paymentSettlement->method('register')->willThrowException($failure);
        $this->expectNothingCancelled($order);
        $messages = $this->collectFailureMessages();

        $controller->execute();

        $this->assertCount(1, $messages);
        $this->assertStringNotContainsString('database', $messages[0]);
        $this->assertSame(['checkout/onepage/failure'], $this->redirects);
    }

    /**
     * @dataProvider laterFailureProvider
     */
    public function testAFailureAfterRegisteringStillReachesTheSuccessPage(\Throwable $failure): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'success']]);
        $this->givenRegistration(null, $order);
        $this->eventManager->method('dispatch')->willThrowException($failure);
        $this->expectNothingCancelled($order);

        $controller->execute();

        $this->assertSame(['checkout/onepage/success'], $this->redirects);
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function mayBePaidProvider(): array
    {
        $failure = function (int $code): \Throwable {
            return new \Pstk\Paystack\Gateway\Exception\ApiException('refused', $code);
        };

        return [
            'first reference not known' => [[]],
            'pending' => [[1 => ['status' => 'pending']]],
            'processing' => [[1 => ['status' => 'processing']]],
            'ongoing transfer' => [[1 => ['status' => 'ongoing', 'channel' => 'bank_transfer']]],
            'bank app approval' => [[1 => ['status' => 'abandoned', 'gateway_response' => 'Charge pending']]],
            'in progress behind an unpaid one' => [[1 => ['status' => 'failed'], 2 => ['status' => 'queued']]],
            'no connection' => [[1 => $failure(0)]],
            'bad key' => [[1 => $failure(401)]],
            'rate limited' => [[1 => $failure(429)]],
            'server error' => [[1 => $failure(500)]],
            'forbidden' => [[1 => $failure(403)]],
            'bad request without a body code' => [[1 => $failure(400)]],
            'not found without a body code' => [[1 => $failure(404)]],
            'no status' => [[1 => []]],
            'error' => [[1 => new \TypeError('unexpected')]],
            'later look-up unanswered' => [[1 => ['status' => 'abandoned'], 2 => $failure(500)]],
        ];
    }

    /**
     * @dataProvider mayBePaidProvider
     */
    public function testAPaymentThatMayStillBeMadeKeepsTheOrder(array $transactions): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions($transactions);
        $this->paymentSettlement->expects($this->never())->method('register');
        $this->stored = $fresh = $this->paystackOrder();
        $order->expects($this->never())->method('registerCancellation');
        $order->expects($this->never())->method('addStatusToHistory');
        $this->expectKept($fresh);
        $this->failurePage->expects($this->never())->method('setErrorMessage');
        $this->logger->expects($this->never())->method('error');
        $notices = $this->collectNotices();

        $controller->execute();

        $this->assertSame([self::KEPT_NOTICE], $notices->getArrayCopy());
        $this->assertSame(['checkout/cart'], $this->redirects);
        $this->assertSame([''], $this->failureWrites, 'An earlier failure message is cleared');
        $this->assertCartPutBack();
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function unpaidProvider(): array
    {
        return [
            'abandoned' => [[1 => ['status' => 'abandoned']]],
            'failed' => [[1 => ['status' => 'failed']]],
            'card left at the bank' => [[1 => ['status' => 'ongoing', 'channel' => 'card']]],
            'all three left unpaid' => [[
                1 => ['status' => 'abandoned'],
                2 => ['status' => 'abandoned'],
                3 => ['status' => 'failed'],
            ]],
        ];
    }

    /**
     * @dataProvider unpaidProvider
     */
    public function testWithNothingPaidOrPendingItCancels(array $transactions): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions($transactions);
        $order->expects($this->never())->method('addStatusToHistory');
        $this->expectCancellation($order);

        $controller->execute();
    }

    /**
     * @return array<string, array{0: array, 1: int, 2: string}>
     */
    public static function paidSomewhereProvider(): array
    {
        $paid = ['status' => 'success'];
        $waiting = ['status' => 'pending'];

        return [
            'paid behind one in progress' => [[1 => $waiting, 2 => $paid], 2, 'checkout/onepage/success'],
            'paid ahead of one in progress' => [[1 => $paid, 2 => $waiting], 1, 'checkout/onepage/success'],
        ];
    }

    /**
     * @dataProvider paidSomewhereProvider
     */
    public function testAPaidReferenceWinsWhereverItIs(array $transactions, int $lookUps, string $redirect): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $asked = [];
        $this->givenTransactions($transactions, $asked);
        $this->givenRegistration(null, $order);
        $this->expectNothingCancelled($order);

        $controller->execute();

        $this->assertCount($lookUps, $asked);
        $this->assertSame([$redirect], $this->redirects);
    }

    public function testAnOrderWithoutAProtectCodeHasNothingToLookUp(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder($this->paystackOrder(Order::STATE_NEW, null, 1, null));
        $this->paystackClient->expects($this->never())->method('lookUpTransaction');
        $this->expectCancellation($order);

        $controller->execute();
    }

    public function testARepeatVisitDoesNotAddTheCommentAgain(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder(
            $this->paystackOrder(Order::STATE_NEW, null, 1, 'abc123', ['another note', self::KEPT_COMMENT])
        );
        $this->givenTransactions([1 => ['status' => 'pending']]);
        $order->expects($this->never())->method('addStatusToHistory');
        $this->orderRepository->expects($this->never())->method('save');
        $this->checkoutSession->expects($this->never())->method('restoreQuote');
        $notices = $this->collectNotices();

        $controller->execute();

        $this->assertSame([self::KEPT_NOTICE], $notices->getArrayCopy());
        $this->assertSame(['checkout/cart'], $this->redirects);
        $this->assertCartPutBack();
    }

    /**
     * @dataProvider laterFailureProvider
     */
    public function testACommentThatCannotBeSavedDoesNotStopTheReturnToTheCart(\Throwable $failure): void
    {
        $controller = $this->createController();
        $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'pending']]);
        $this->orderRepository->method('save')->willThrowException($failure);
        $this->checkoutSession->expects($this->never())->method('restoreQuote');
        $this->logger->expects($this->once())->method('error');
        $notices = $this->collectNotices();

        $controller->execute();

        $this->assertSame([self::KEPT_NOTICE], $notices->getArrayCopy());
        $this->assertSame(['checkout/cart'], $this->redirects);
        $this->assertCartPutBack();
    }

    /**
     * @return array<string, array{0: string, 1: \Throwable}>
     */
    public static function cartFailureProvider(): array
    {
        return [
            'quote gone' => ['get', new \Magento\Framework\Exception\NoSuchEntityException()],
            'load breaks' => ['get', new \TypeError('database')],
            'save fails' => ['save', new \RuntimeException('database')],
            'save breaks' => ['save', new \TypeError('database')],
        ];
    }

    /**
     * @dataProvider cartFailureProvider
     */
    public function testACartThatCannotBeRestoredStillShowsTheNotice(string $step, \Throwable $failure): void
    {
        $controller = $this->createController();
        $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'pending']]);
        $broken = $this->createMock(\Magento\Quote\Api\CartRepositoryInterface::class);
        $broken->method('get')->willReturn($this->quote);
        $broken->method($step)->willThrowException($failure);
        $property = new \ReflectionProperty(Recreate::class, 'quoteRepository');
        $property->setValue($controller, $broken);
        $this->checkoutSession->expects($this->never())->method('replaceQuote');
        $this->logger->expects($this->once())
            ->method('error')
            ->with('Paystack: could not restore the cart', $this->anything());
        $notices = $this->collectNotices();

        $controller->execute();

        $this->assertSame([self::KEPT_NOTICE], $notices->getArrayCopy());
        $this->assertSame(['checkout/cart'], $this->redirects);
    }

    public function testAHistoryRowWithoutACommentIsNotTheKeptNote(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder($this->paystackOrder(Order::STATE_NEW, null, 1, 'abc123', [null]));
        $this->givenTransactions([1 => ['status' => 'pending']]);
        $this->expectKept($order);
        $this->logger->expects($this->never())->method('error');

        $controller->execute();
    }

    public function testAnOrderNeverStartedIsAskedAboutAndCancelledWhenNotKnown(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder($this->unmarkedOrder());
        $asked = [];
        $this->givenTransactions([], $asked);
        $order->expects($this->never())->method('addStatusToHistory');
        $this->expectCancellation($order);

        $controller->execute();

        $this->assertSame([$this->reference(1)], $asked);
        $this->assertSame(['checkout'], $this->redirects);
    }

    public function testAnUnmarkedOrderFoundPaidIsSettled(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder($this->unmarkedOrder());
        $this->givenTransactions([1 => ['status' => 'success']]);
        $this->paymentSettlement->expects($this->once())
            ->method('register')
            ->with($this->anything(), $this->identicalTo($order))
            ->willReturn(['reason' => null, 'order' => $order, 'historyRecorded' => false]);
        $this->expectNothingCancelled($order);

        $controller->execute();

        $this->assertSame(['checkout/onepage/success'], $this->redirects);
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function unmarkedInProgressProvider(): array
    {
        return [
            'first reference' => [[1 => ['status' => 'pending']]],
            'behind an unanswered one' => [[
                1 => ['status' => 'pending'],
                2 => new \Pstk\Paystack\Gateway\Exception\ApiException('outage', 0),
            ]],
        ];
    }

    /**
     * @dataProvider unmarkedInProgressProvider
     */
    public function testAnUnmarkedOrderWithAPaymentInProgressIsKept(array $transactions): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder($this->unmarkedOrder());
        $this->givenTransactions($transactions);
        $this->expectKept($order);
        $notices = $this->collectNotices();

        $controller->execute();

        $this->assertSame([self::KEPT_NOTICE], $notices->getArrayCopy());
        $this->assertSame(['checkout/cart'], $this->redirects);
        $this->assertCartPutBack();
    }

    /**
     * @return array<string, array{0: array, 1: float[], 2: int}>
     */
    public static function unmarkedUnansweredProvider(): array
    {
        $failure = function (int $code): \Throwable {
            return new \Pstk\Paystack\Gateway\Exception\ApiException('refused', $code);
        };

        return [
            'outage' => [[1 => $failure(0)], [], 1],
            'bad key' => [[1 => $failure(401)], [], 1],
            'budget used up' => [[1 => ['status' => 'abandoned']], [3.25], 1],
            'unpaid, then unanswered' => [[1 => ['status' => 'abandoned'], 2 => $failure(500)], [], 2],
        ];
    }

    /**
     * @dataProvider unmarkedUnansweredProvider
     */
    public function testAnUnmarkedOrderWithNoAnswerIsCancelled(array $transactions, array $takes, int $lookUps): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder($this->unmarkedOrder());
        $asked = [];
        $this->givenTransactions($transactions, $asked);
        $this->lookUpTakes = $takes;
        $order->expects($this->never())->method('addStatusToHistory');
        $this->expectCancellation($order);

        $controller->execute();

        $this->assertCount($lookUps, $asked);
        $this->assertSame(['checkout'], $this->redirects);
    }

    public function testAStartedOrderUnpaidThenNotKnownIsCancelled(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $asked = [];
        $this->givenTransactions([1 => ['status' => 'abandoned']], $asked);
        $this->expectCancellation($order);

        $controller->execute();

        $this->assertSame([$this->reference(1), $this->reference(2)], $asked);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function releasedArgumentsProvider(): array
    {
        return ['the 13 required' => [false], 'all 16' => [true]];
    }

    /**
     * @dataProvider releasedArgumentsProvider
     */
    public function testASubclassPassingTheReleasedArgumentsStillBuilds(bool $all): void
    {
        $quotes = $this->createMock(\Magento\Quote\Api\CartRepositoryInterface::class);
        $fallbacks = [
            \Magento\Quote\Api\CartRepositoryInterface::class => $quotes,
            TransactionValidator::class => $this->createMock(TransactionValidator::class),
            PaymentSettlement::class => $this->createMock(PaymentSettlement::class),
            \Pstk\Paystack\Model\WebhookOrderResolver::class =>
                $this->createMock(\Pstk\Paystack\Model\WebhookOrderResolver::class),
        ];
        $objectManager = $this->createMock(\Magento\Framework\ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnCallback(function ($type) use ($fallbacks) {
            return $fallbacks[$type];
        });

        $arguments = [
            $this->createMock(Context::class),
            $this->createMock(PageFactory::class),
            $this->createMock(OrderRepositoryInterface::class),
            $this->createMock(Order::class),
            $this->createMock(CheckoutSession::class),
            $this->createMock(PaymentHelper::class),
            $this->createMock(MessageManager::class),
            $this->createMock(ConfigProvider::class),
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(EventManager::class),
            $this->createMock(HttpRequest::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(PaystackApiClient::class),
        ];
        if ($all) {
            array_push(
                $arguments,
                $fallbacks[TransactionValidator::class],
                $fallbacks[PaymentSettlement::class],
                $fallbacks[\Pstk\Paystack\Model\WebhookOrderResolver::class]
            );
        }

        $instance = new \ReflectionProperty(\Magento\Framework\App\ObjectManager::class, '_instance');
        $before = $instance->getValue();
        \Magento\Framework\App\ObjectManager::setInstance($objectManager);
        try {
            $controller = new class(...$arguments) extends Recreate {
            };
        } finally {
            $instance->setValue(null, $before);
        }

        $property = new \ReflectionProperty(Recreate::class, 'quoteRepository');
        $this->assertSame($quotes, $property->getValue($controller));
    }

    /**
     * @return array<string, array{0: int|null, 1: int|null}>
     */
    public static function noLastIdsProvider(): array
    {
        return ['no quote id' => [null, 7], 'no order id' => [42, null]];
    }

    /**
     * @dataProvider noLastIdsProvider
     */
    public function testAFailureMessageGoesToTheCartWhenTheFailurePageWouldNotShow(
        ?int $quoteId,
        ?int $orderId
    ): void {
        $controller = $this->createController();
        $this->lastQuoteId = $quoteId;
        $this->lastOrderId = $orderId;
        $this->primeOrder($this->paystackOrder(Order::STATE_HOLDED));
        $errors = [];
        $this->messageManager->method('addErrorMessage')->willReturnCallback(function ($message) use (&$errors) {
            $errors[] = (string) $message;
        });

        $controller->execute();

        $this->assertSame([self::COULD_NOT_RESTART], $errors);
        $this->assertSame(['checkout/cart'], $this->redirects);
        $this->assertSame([], $this->failureWrites);
    }

    public function testAKeptOrderFoundPaidOnReloadGoesToTheSuccessPage(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'pending']]);
        $this->stored = $fresh = $this->paystackOrder(Order::STATE_PROCESSING, 5000.00);
        $this->expectNothingCancelled($order, $fresh);
        $fresh->expects($this->never())->method('addStatusToHistory');

        $controller->execute();

        $this->assertSame(['checkout/onepage/success'], $this->redirects);
    }

    public function testAKeptOrderShowingAPaymentButNotYetAdvancedGoesToTheSuccessPage(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'pending']]);
        $this->stored = $fresh = $this->paystackOrder(Order::STATE_NEW, 5000.00);
        $this->expectNothingCancelled($order, $fresh);
        $fresh->expects($this->never())->method('addStatusToHistory');
        $this->messageManager->expects($this->never())->method('addNoticeMessage');

        $controller->execute();

        $this->assertSame(['checkout/onepage/success'], $this->redirects);
        $this->assertSame([], $this->cartCalls);
    }

    /**
     * @dataProvider laterFailureProvider
     */
    public function testAKeptOrderThatCannotBeReloadedGetsNoComment(\Throwable $failure): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'pending']]);
        $this->stored = $failure;
        $order->expects($this->never())->method('addStatusToHistory');
        $this->orderRepository->expects($this->never())->method('save');
        $this->checkoutSession->expects($this->never())->method('restoreQuote');
        $notices = $this->collectNotices();

        $controller->execute();

        $this->assertSame([self::KEPT_NOTICE], $notices->getArrayCopy());
        $this->assertSame(['checkout/cart'], $this->redirects);
        $this->assertCartPutBack();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function noLongerRestartableProvider(): array
    {
        return ['held' => [Order::STATE_HOLDED], 'cancelled' => [Order::STATE_CANCELED]];
    }

    /**
     * @dataProvider noLongerRestartableProvider
     */
    public function testAnOrderNoLongerRestartableIsRefusedRatherThanKept(string $state): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'pending']]);
        $this->stored = $fresh = $this->paystackOrder($state);
        $this->expectNothingCancelled($order, $fresh);
        $order->expects($this->never())->method('addStatusToHistory');
        $fresh->expects($this->never())->method('addStatusToHistory');
        $this->messageManager->expects($this->never())->method('addNoticeMessage');
        $messages = $this->collectFailureMessages();

        $controller->execute();

        $this->assertSame([self::COULD_NOT_RESTART], $messages->getArrayCopy());
        $this->assertSame(['checkout/onepage/failure'], $this->redirects);
        $this->assertSame([], $this->cartCalls);
    }

    public function testTheReloadedOrderIsTheOneCancelledAndSaved(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'abandoned']]);
        $this->stored = $fresh = $this->paystackOrder();
        $order->expects($this->never())->method('registerCancellation');
        $this->expectCancellation($fresh);

        $controller->execute();
    }

    /**
     * @return array<string, array{0: string, 1: float|null, 2: string}>
     */
    public static function changedMeanwhileProvider(): array
    {
        return [
            'paid by a webhook' => [Order::STATE_PROCESSING, 5000.00, 'checkout/onepage/success'],
            'held' => [Order::STATE_HOLDED, null, 'checkout/onepage/failure'],
            'cancelled' => [Order::STATE_CANCELED, null, 'checkout/onepage/failure'],
        ];
    }

    /**
     * @dataProvider changedMeanwhileProvider
     */
    public function testAnOrderThatChangedMeanwhileIsNotOverwritten(
        string $state,
        ?float $paid,
        string $redirect
    ): void {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'abandoned']]);
        $this->stored = $fresh = $this->paystackOrder($state, $paid);
        $this->expectNothingCancelled($order, $fresh);

        $controller->execute();

        $this->assertSame([$redirect], $this->redirects);
    }

    public function testAReloadedOrderThatIsPaidIsNotCancelledWhateverItsState(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'abandoned']]);
        $this->stored = $fresh = $this->paystackOrder(Order::STATE_NEW, 5000.00);
        $this->expectNothingCancelled($order, $fresh);

        $controller->execute();

        $this->assertSame(['checkout/onepage/success'], $this->redirects);
    }

    /**
     * @return array<string, array{0: \Throwable|null}>
     */
    public static function unreadableOrderProvider(): array
    {
        return [
            'gone' => [new \Magento\Framework\Exception\NoSuchEntityException()],
            'database error' => [new \RuntimeException('db')],
            'type error' => [new \TypeError('db')],
            'not an order' => [null],
        ];
    }

    /**
     * @dataProvider unreadableOrderProvider
     */
    public function testAnOrderThatCannotBeReloadedIsNotCancelled(?\Throwable $failure): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder();
        $this->givenTransactions([1 => ['status' => 'abandoned']]);
        $this->stored = $failure ?? $this->createMock(\Magento\Sales\Api\Data\OrderInterface::class);
        $this->expectNothingCancelled($order);
        $messages = $this->collectFailureMessages();

        $controller->execute();

        $this->assertSame([self::COULD_NOT_RESTART], $messages->getArrayCopy());
    }

    public function testTheGuardsRunBeforeAnyCallToPaystack(): void
    {
        $controller = $this->createController();
        $this->primeOrder($this->paystackOrder(Order::STATE_PROCESSING));
        $this->paystackClient->expects($this->never())->method('lookUpTransaction');

        $controller->execute();
    }

    public function testRecreateStaysReachableByGet(): void
    {
        $this->assertNotInstanceOf(
            \Magento\Framework\App\Action\HttpPostActionInterface::class,
            $this->createController()
        );
    }

    /**
     * @dataProvider paystackFailureProvider
     */
    public function testAPaystackFailureLogsNoCredentialAndKeepsTheOrder(array $response): void
    {
        $controller = $this->createController($this->failingClient($response));
        $this->recordLines($this->logger);
        $order = $this->primeOrder();
        $this->expectKept($order);
        $notices = $this->collectNotices();

        $controller->execute();

        $this->assertNoCredentialIn($this->lines);
        $this->assertSame([self::KEPT_NOTICE], $notices->getArrayCopy());
    }
}

class ClockedRecreate extends Recreate
{
    /** @var \Closure */
    public $clock;

    protected function now(): float
    {
        return ($this->clock)();
    }
}
