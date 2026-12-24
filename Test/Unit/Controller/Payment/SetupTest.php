<?php

namespace Pstk\Paystack\Test\Unit\Controller\Payment;

use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Test\Unit\Fixture\FailsAtPaystack;
use Pstk\Paystack\Test\Unit\Fixture\StubsFailurePageSession;
use PHPUnit\Framework\MockObject\MockObject;
use Pstk\Paystack\Controller\Payment\Setup;
use Pstk\Paystack\Gateway\PaystackApiClient;
use Pstk\Paystack\Gateway\HttpTransport;
use Pstk\Paystack\Test\Unit\Fixture\RestrictedKeys;
use Pstk\Paystack\Gateway\Validator\TransactionValidator;
use Pstk\Paystack\Gateway\Exception\ApiException;
use Pstk\Paystack\Model\Payment\Paystack;
use Pstk\Paystack\Model\PaymentSettlement;
use Pstk\Paystack\Model\Ui\ConfigProvider;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\RedirectInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Event\Manager as EventManager;
use Magento\Framework\View\Result\PageFactory;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\MethodInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class SetupTest extends TestCase
{
    use FailsAtPaystack;
    use StubsFailurePageSession;

    private const START_FAILED = 'We could not start your Paystack payment. Please try again or contact support '
        . 'if the problem continues.';

    /** @var MockObject|PaystackApiClient */
    private $paystackClient;

    /** @var MockObject|CheckoutSession */
    private $checkoutSession;

    /** @var MockObject|OrderInterface */
    private $orderInterface;

    /** @var MockObject|PaymentHelper */
    private $paymentHelper;

    /** @var MockObject|StoreManagerInterface */
    private $storeManager;

    /** @var MockObject|OrderRepositoryInterface */
    private $orderRepository;

    /** @var MockObject|MessageManager */
    private $messageManager;

    /** @var MockObject|Redirect */
    private $redirect;

    /** @var MockObject|TransactionValidator */
    private $transactionValidator;

    /** @var string[] Paths redirected to */
    private $redirects = [];

    /** @var string[] Calls that reached the transport, as "method path" */
    private $sent = [];

    private function createController(?PaystackApiClient $client = null, ?LoggerInterface $logger = null): Setup
    {
        $this->paystackClient = $client ?? $this->createMock(PaystackApiClient::class);
        $this->checkoutSession = $this->createMock(CheckoutSession::class);
        $this->stubFailurePageSession($this->checkoutSession);
        $this->orderInterface = $this->createMock(Order::class);
        $this->paymentHelper = $this->createMock(PaymentHelper::class);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->messageManager = $this->createMock(MessageManager::class);

        // Each test stubs expectedSubunits() with the value it expects — see
        // the individual tests below. Not called at all when the missing-
        // currency/grand-total guards short-circuit first.
        $this->transactionValidator = $this->createMock(TransactionValidator::class);

        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setUrl')->willReturnSelf();

        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($this->redirect);

        $context = $this->createMock(Context::class);
        $request = $this->createMock(HttpRequest::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResponse')->willReturn($this->createMock(\Magento\Framework\App\ResponseInterface::class));
        $context->method('getObjectManager')->willReturn($this->createMock(\Magento\Framework\ObjectManagerInterface::class));
        $context->method('getEventManager')->willReturn($this->createMock(EventManager::class));
        $context->method('getMessageManager')->willReturn($this->messageManager);
        $redirector = $this->createMock(RedirectInterface::class);
        $redirector->method('redirect')->willReturnCallback(function ($response, $path) {
            $this->redirects[] = $path;
        });
        $context->method('getRedirect')->willReturn($redirector);
        $context->method('getActionFlag')->willReturn($this->createMock(\Magento\Framework\App\ActionFlag::class));
        $context->method('getView')->willReturn($this->createMock(\Magento\Framework\App\ViewInterface::class));
        $context->method('getUrl')->willReturn($this->createMock(\Magento\Framework\UrlInterface::class));
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);
        $context->method('getResultFactory')->willReturn(
            $this->createMock(\Magento\Framework\Controller\ResultFactory::class)
        );

        return new Setup(
            $context,
            $this->createMock(PageFactory::class),
            $this->orderRepository,
            $this->orderInterface,
            $this->checkoutSession,
            $this->paymentHelper,
            $this->messageManager,
            $this->createMock(ConfigProvider::class),
            $this->storeManager,
            $this->createMock(EventManager::class),
            $request,
            $logger ?? $this->createMock(LoggerInterface::class),
            $this->paystackClient,
            $this->transactionValidator,
            $this->createMock(PaymentSettlement::class),
            $this->createMock(\Pstk\Paystack\Model\WebhookOrderResolver::class)
        );
    }

    public function testSuccessfulSetupRedirectsToPaystack(): void
    {
        $controller = $this->createController();

        $lastOrder = $this->createMock(Order::class);
        $lastOrder->method('getIncrementId')->willReturn('000000001');
        $this->checkoutSession->method('getLastRealOrder')->willReturn($lastOrder);

        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn(Paystack::CODE);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getCustomerFirstname')->willReturn('John');
        $order->method('getCustomerLastname')->willReturn('Doe');
        $order->method('getGrandTotal')->willReturn(5000.00);
        $order->method('getCustomerEmail')->willReturn('john@example.com');
        $order->method('getIncrementId')->willReturn('000000001');
        $order->method('getOrderCurrencyCode')->willReturn('NGN');

        $this->orderInterface->method('loadByIncrementId')
            ->with('000000001')
            ->willReturn($order);

        $methodInstance = $this->createMock(MethodInterface::class);
        $methodInstance->method('getCode')->willReturn(Paystack::CODE);
        $this->paymentHelper->method('getMethodInstance')
            ->with(Paystack::CODE)
            ->willReturn($methodInstance);

        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.com/');
        $this->storeManager->method('getStore')->willReturn($store);

        $this->transactionValidator->method('expectedSubunits')->willReturn(500000);

        $txResponse = (object) [
            'data' => (object) [
                'authorization_url' => 'https://checkout.paystack.com/abc123',
            ],
        ];
        $this->paystackClient->expects($this->once())
            ->method('initializeTransaction')
            ->with($this->callback(function ($params) {
                return $params['amount'] === 500000 // kobo, integer subunit
                    && $params['currency'] === 'NGN'
                    && $params['email'] === 'john@example.com'
                    && $params['reference'] === '000000001'
                    && $params['callback_url'] === 'https://example.com/paystack/payment/callback';
            }))
            ->willReturn($txResponse);

        $this->redirect->expects($this->once())
            ->method('setUrl')
            ->with('https://checkout.paystack.com/abc123');

        $controller->execute();
    }

    /**
     * Paystack rejects a non-integer amount outright ("amount" must be an integer,
     * invalid_amount), so the customer cannot pay at all. Only totals whose
     * grandTotal*100 is NOT exactly representable as a float exercise that: 5000.00
     * gives a clean 500000.0, but 19.99 gives 1998.9999999999998. These cases are
     * what distinguishes round() from truncation -- (int)(19.99*100) is 1998, which
     * would silently undercharge and pass a 5000.00-only assertion.
     *
     * @dataProvider inexactTotalProvider
     */
    public function testFractionalTotalsAreSentAsIntegerSubunits(float $grandTotal, int $expectedSubunits): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder($grandTotal, 'NGN');
        $this->transactionValidator->method('expectedSubunits')->willReturn($expectedSubunits);

        $this->paystackClient->expects($this->once())
            ->method('initializeTransaction')
            ->with($this->callback(function ($params) use ($expectedSubunits) {
                return $params['amount'] === $expectedSubunits
                    && is_int($params['amount']);
            }))
            ->willReturn((object) ['data' => (object) ['authorization_url' => 'https://checkout.paystack.com/abc123']]);

        $controller->execute();
    }

    public static function inexactTotalProvider(): array
    {
        return [
            '19.99 -> 1999' => [19.99, 1999],
            '8.21 -> 821'   => [8.21, 821],
            '1.10 -> 110'   => [1.10, 110],
            '0.29 -> 29'    => [0.29, 29],
        ];
    }

    /**
     * Paystack accepts a null currency silently and substitutes the integration's
     * own default, so an empty order currency must fail closed rather than charge
     * in whatever currency the merchant happens to have configured.
     */
    public function testMissingOrderCurrencyIsRejectedBeforeCallingPaystack(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder(100.00, null);
        $order->method('getStatus')->willReturn('pending');

        $this->paystackClient->expects($this->never())->method('initializeTransaction');

        $order->expects($this->once())
            ->method('addStatusToHistory')
            ->with('pending', $this->stringContains('no currency code'));

        $controller->execute();
    }

    /**
     * A malformed grand total (missing/zero/non-numeric) must fail closed
     * rather than silently send amount:0 to Paystack, letting a customer
     * "pay" nothing with a success response and no trace.
     */
    public function testMissingGrandTotalIsRejectedBeforeCallingPaystack(): void
    {
        $controller = $this->createController();

        $lastOrder = $this->createMock(Order::class);
        $lastOrder->method('getIncrementId')->willReturn('000000001');
        $this->checkoutSession->method('getLastRealOrder')->willReturn($lastOrder);

        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn(Paystack::CODE);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getStatus')->willReturn('pending');
        $order->method('getCustomerFirstname')->willReturn('John');
        $order->method('getCustomerLastname')->willReturn('Doe');
        $order->method('getGrandTotal')->willReturn(null);
        $order->method('getCustomerEmail')->willReturn('john@example.com');
        $order->method('getIncrementId')->willReturn('000000001');
        $order->method('getOrderCurrencyCode')->willReturn('NGN');

        $this->orderInterface->method('loadByIncrementId')->willReturn($order);

        $methodInstance = $this->createMock(MethodInterface::class);
        $methodInstance->method('getCode')->willReturn(Paystack::CODE);
        $this->paymentHelper->method('getMethodInstance')->willReturn($methodInstance);

        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.com/');
        $this->storeManager->method('getStore')->willReturn($store);

        $this->paystackClient->expects($this->never())->method('initializeTransaction');

        $order->expects($this->once())
            ->method('addStatusToHistory')
            ->with('pending', $this->stringContains('grand total'));

        $controller->execute();
    }

    /**
     * A grand total of exactly 0.00 is numeric (unlike null), so it takes the
     * `is_numeric($grandTotal) ? $this->transactionValidator->expectedSubunits($order) : 0`
     * branch of the guard rather than the "not numeric" else — pinning that a
     * numeric-but-zero total is rejected too, not just a missing/non-numeric
     * one. Note: from this test's vantage point the observable outcome
     * (never call Paystack, same "grand total" history message) is identical
     * to testMissingGrandTotalIsRejectedBeforeCallingPaystack; it does not by
     * itself prove expectedSubunits() was reached rather than short-circuited,
     * only that this distinct input value produces the same fail-closed
     * result.
     */
    public function testZeroGrandTotalIsRejectedBeforeCallingPaystack(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder(0.00, 'NGN');
        $order->method('getStatus')->willReturn('pending');
        $this->transactionValidator->method('expectedSubunits')->willReturn(0);

        $this->paystackClient->expects($this->never())->method('initializeTransaction');

        $order->expects($this->once())
            ->method('addStatusToHistory')
            ->with('pending', $this->stringContains('grand total'));

        $controller->execute();
    }

    /**
     * A negative grand total is numeric too, and must be rejected by the same
     * `$amount <= 0` guard rather than being sent to Paystack as a negative
     * subunit amount.
     */
    public function testNegativeGrandTotalIsRejectedBeforeCallingPaystack(): void
    {
        $controller = $this->createController();
        $order = $this->primeOrder(-19.99, 'NGN');
        $order->method('getStatus')->willReturn('pending');
        $this->transactionValidator->method('expectedSubunits')->willReturn(-1999);

        $this->paystackClient->expects($this->never())->method('initializeTransaction');

        $order->expects($this->once())
            ->method('addStatusToHistory')
            ->with('pending', $this->stringContains('grand total'));

        $controller->execute();
    }

    /**
     * A non-numeric STRING grand total (distinct from null/0.00/negative,
     * all of which are themselves numeric): Setup.php carries its own
     * `is_numeric($grandTotal)` guard ahead of calling
     * `$this->transactionValidator->expectedSubunits($order)` — this pins
     * that end-to-end through Setup.php, not just inside
     * TransactionValidator's own unit tests, and confirms
     * expectedSubunits() is never even called in this case (the ternary's
     * "not numeric" branch uses the literal 0 directly, short-circuiting the
     * validator call entirely).
     */
    public function testNonNumericStringGrandTotalIsRejectedBeforeCallingPaystack(): void
    {
        $controller = $this->createController();

        $lastOrder = $this->createMock(Order::class);
        $lastOrder->method('getIncrementId')->willReturn('000000001');
        $this->checkoutSession->method('getLastRealOrder')->willReturn($lastOrder);

        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn(Paystack::CODE);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getStatus')->willReturn('pending');
        $order->method('getCustomerFirstname')->willReturn('John');
        $order->method('getCustomerLastname')->willReturn('Doe');
        $order->method('getGrandTotal')->willReturn('not-a-number');
        $order->method('getCustomerEmail')->willReturn('john@example.com');
        $order->method('getIncrementId')->willReturn('000000001');
        $order->method('getOrderCurrencyCode')->willReturn('NGN');

        $this->orderInterface->method('loadByIncrementId')->willReturn($order);

        $methodInstance = $this->createMock(MethodInterface::class);
        $methodInstance->method('getCode')->willReturn(Paystack::CODE);
        $this->paymentHelper->method('getMethodInstance')->willReturn($methodInstance);

        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.com/');
        $this->storeManager->method('getStore')->willReturn($store);

        $this->transactionValidator->expects($this->never())->method('expectedSubunits');
        $this->paystackClient->expects($this->never())->method('initializeTransaction');

        $order->expects($this->once())
            ->method('addStatusToHistory')
            ->with('pending', $this->stringContains('grand total'));

        $controller->execute();
    }

    /**
     * Shared happy-path scaffolding for the cases above.
     *
     * @return MockObject|Order
     */
    private function primeOrder(float $grandTotal, ?string $currencyCode)
    {
        $lastOrder = $this->createMock(Order::class);
        $lastOrder->method('getIncrementId')->willReturn('000000001');
        $this->checkoutSession->method('getLastRealOrder')->willReturn($lastOrder);

        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn(Paystack::CODE);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getCustomerFirstname')->willReturn('John');
        $order->method('getCustomerLastname')->willReturn('Doe');
        $order->method('getGrandTotal')->willReturn($grandTotal);
        $order->method('getCustomerEmail')->willReturn('john@example.com');
        $order->method('getIncrementId')->willReturn('000000001');
        $order->method('getOrderCurrencyCode')->willReturn($currencyCode);

        $this->orderInterface->method('loadByIncrementId')->willReturn($order);

        $methodInstance = $this->createMock(MethodInterface::class);
        $methodInstance->method('getCode')->willReturn(Paystack::CODE);
        $this->paymentHelper->method('getMethodInstance')->willReturn($methodInstance);

        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.com/');
        $this->storeManager->method('getStore')->willReturn($store);

        return $order;
    }

    public function testApiExceptionSavesStatusHistory(): void
    {
        $controller = $this->createController();

        $lastOrder = $this->createMock(Order::class);
        $lastOrder->method('getIncrementId')->willReturn('000000001');
        $this->checkoutSession->method('getLastRealOrder')->willReturn($lastOrder);

        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn(Paystack::CODE);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getStatus')->willReturn('pending');
        $order->method('getCustomerFirstname')->willReturn('John');
        $order->method('getCustomerLastname')->willReturn('Doe');
        $order->method('getGrandTotal')->willReturn(100.00);
        $order->method('getCustomerEmail')->willReturn('john@test.com');
        $order->method('getIncrementId')->willReturn('000000001');
        $order->method('getOrderCurrencyCode')->willReturn('NGN');

        $this->orderInterface->method('loadByIncrementId')->willReturn($order);

        $methodInstance = $this->createMock(MethodInterface::class);
        $methodInstance->method('getCode')->willReturn(Paystack::CODE);
        $this->paymentHelper->method('getMethodInstance')->willReturn($methodInstance);

        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.com/');
        $this->storeManager->method('getStore')->willReturn($store);

        $this->transactionValidator->method('expectedSubunits')->willReturn(10000);

        $this->paystackClient->method('initializeTransaction')
            ->willThrowException(new ApiException('Invalid key'));

        $order->expects($this->once())
            ->method('addStatusToHistory')
            ->with('pending', 'Invalid key');

        $this->orderRepository->expects($this->once())
            ->method('save')
            ->with($order);

        // The raw ApiException message ("Invalid key" — built from curl_error()
        // and Paystack's raw response body in real use) must never reach the
        // customer-facing failure page; only the fixed, safe string may.
        $this->failurePage->expects($this->once())
            ->method('setErrorMessage')
            ->with($this->callback(function ($message) {
                $text = (string) $message;
                return !str_contains($text, 'Invalid key')
                    && str_contains($text, 'We could not start your Paystack payment');
            }));

        $controller->execute();
    }

    public function testGenericThrowableShowsSafeMessageAndDoesNotLeakDetail(): void
    {
        $controller = $this->createController();

        $lastOrder = $this->createMock(Order::class);
        $lastOrder->method('getIncrementId')->willReturn('000000001');
        $this->checkoutSession->method('getLastRealOrder')->willReturn($lastOrder);

        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn(Paystack::CODE);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getStatus')->willReturn('pending');
        $order->method('getCustomerFirstname')->willReturn('John');
        $order->method('getCustomerLastname')->willReturn('Doe');
        $order->method('getGrandTotal')->willReturn(100.00);
        $order->method('getCustomerEmail')->willReturn('john@test.com');
        $order->method('getIncrementId')->willReturn('000000001');
        $order->method('getOrderCurrencyCode')->willReturn('NGN');

        $this->orderInterface->method('loadByIncrementId')->willReturn($order);

        $methodInstance = $this->createMock(MethodInterface::class);
        $methodInstance->method('getCode')->willReturn(Paystack::CODE);
        $this->paymentHelper->method('getMethodInstance')->willReturn($methodInstance);

        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.com/');
        $this->storeManager->method('getStore')->willReturn($store);

        $this->transactionValidator->method('expectedSubunits')->willReturn(10000);

        // A non-ApiException throwable (e.g. a malformed Paystack response, a
        // missing store URL) must be caught too — not just ApiException — and
        // must never surface its own message to the customer.
        $this->paystackClient->method('initializeTransaction')
            ->willThrowException(new \RuntimeException('unexpected internal detail'));

        $this->failurePage->expects($this->once())
            ->method('setErrorMessage')
            ->with($this->callback(function ($message) {
                $text = (string) $message;
                return !str_contains($text, 'unexpected internal detail')
                    && str_contains($text, 'We could not start your Paystack payment');
            }));

        $controller->execute();
    }

    public function testTheInitializeRequestKeepsItsExactFields(): void
    {
        $controller = $this->createController();
        $this->primeOrder(5000.00, 'NGN');
        $this->transactionValidator->method('expectedSubunits')->willReturn(500000);

        $sent = null;
        $this->paystackClient->expects($this->once())
            ->method('initializeTransaction')
            ->willReturnCallback(function (array $params) use (&$sent) {
                $sent = $params;

                return (object) ['data' => (object) ['authorization_url' => 'https://checkout.paystack.com/abc123']];
            });

        $controller->execute();

        $expected = [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'amount' => 500000,
            'email' => 'john@example.com',
            'reference' => '000000001',
            'currency' => 'NGN',
            'callback_url' => 'https://example.com/paystack/payment/callback',
            'metadata' => ['custom_fields' => [
                ['display_name' => 'Plugin', 'variable_name' => 'plugin', 'value' => 'magento-2'],
            ]],
        ];
        ksort($expected);
        ksort($sent);
        $this->assertSame($expected, $sent);
    }

    public function testAFailureWithoutAMessageClearsAnEarlierOne(): void
    {
        $controller = $this->createController();
        $other = $this->createMock(MethodInterface::class);
        $other->method('getCode')->willReturn('checkmo');
        $lastOrder = $this->createMock(Order::class);
        $lastOrder->method('getIncrementId')->willReturn('000000002');
        $order = $this->createMock(Order::class);
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn(Paystack::CODE);
        $order->method('getPayment')->willReturn($payment);
        $this->checkoutSession->method('getLastRealOrder')->willReturn($lastOrder);
        $this->orderInterface->method('loadByIncrementId')->willReturn($order);
        $this->paymentHelper->method('getMethodInstance')->willReturn($other);
        $this->failurePage->expects($this->never())->method('setErrorMessage');

        $controller->execute();

        $this->assertSame([''], $this->failureWrites);
    }

    public function testAFailureWithoutAMessageOrFailurePageAddsNoEmptyMessage(): void
    {
        $controller = $this->createController();
        $this->lastQuoteId = $this->lastOrderId = null;
        $other = $this->createMock(MethodInterface::class);
        $other->method('getCode')->willReturn('checkmo');
        $lastOrder = $this->createMock(Order::class);
        $lastOrder->method('getIncrementId')->willReturn('000000002');
        $order = $this->createMock(Order::class);
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn(Paystack::CODE);
        $order->method('getPayment')->willReturn($payment);
        $this->checkoutSession->method('getLastRealOrder')->willReturn($lastOrder);
        $this->orderInterface->method('loadByIncrementId')->willReturn($order);
        $this->paymentHelper->method('getMethodInstance')->willReturn($other);
        $this->messageManager->expects($this->never())->method('addErrorMessage');

        $controller->execute();

        $this->assertSame([], $this->failureWrites);
    }

    /**
     * @return array{0: Setup, 1: MockObject|Order}
     */
    private function createFailingController(PaystackApiClient $client): array
    {
        $logger = $this->createMock(LoggerInterface::class);
        $this->recordLines($logger);
        $controller = $this->createController($client, $logger);
        $order = $this->primeOrder(5000.00, 'NGN');
        $order->method('getStatus')->willReturn('pending');
        $this->transactionValidator->method('expectedSubunits')->willReturn(500000);

        return [$controller, $order];
    }

    /**
     * @dataProvider paystackFailureProvider
     */
    public function testAPaystackFailureLogsNoCredentialAndShowsTheGenericMessage(array $response): void
    {
        [$controller] = $this->createFailingController($this->failingClient($response));

        $controller->execute();

        $this->assertNoCredentialIn($this->lines);
        $this->assertSame([self::START_FAILED], $this->failureWrites);
        $this->assertSame(['error'], array_keys($this->lines[0][2]));
        $this->assertIsString($this->lines[0][2]['error']);
    }

    /**
     * @return array<string, array{0: string, 1: string}> A paystackFailureProvider() case and
     *     what the log names
     */
    public static function refusedKeyProvider(): array
    {
        return [
            'missing permission' => ['scope refusal', 'Transactions write'],
            'another 403' => ['another 403', 'Not allowed for this business'],
            'refused key' => ['refused key', 'Invalid key'],
        ];
    }

    /**
     * @dataProvider refusedKeyProvider
     */
    public function testARefusedKeyIsLoggedButNotWrittenToTheOrder(string $failure, string $logged): void
    {
        $response = self::paystackFailureProvider()[$failure][0];
        [$controller, $order] = $this->createFailingController($this->failingClient($response));
        $order->expects($this->once())
            ->method('addStatusToHistory')
            ->with('pending', "Paystack: the payment could not be started. See the store's log.");
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $controller->execute();

        $this->assertStringContainsString($logged, $this->lines[0][2]['error']);
    }

    public function testAnyOtherPaystackRefusalStillReachesTheOrderHistory(): void
    {
        $response = [
            'status' => 400,
            'body' => '{"status":false,"message":"Currency not supported"}',
            'error' => null,
            'errno' => 0,
        ];
        [$controller, $order] = $this->createFailingController($this->failingClient($response));
        $order->expects($this->once())
            ->method('addStatusToHistory')
            ->with('pending', 'Currency not supported');

        $controller->execute();
    }

    /**
     * A real client whose initialize succeeds and whose look-up gets the given answer.
     */
    private function clientWithLookUp(array $lookUp): PaystackApiClient
    {
        $method = $this->createMock(MethodInterface::class);
        $method->method('getConfigData')->willReturnCallback(function ($field) {
            return ['test_mode' => true, 'test_secret_key' => RestrictedKeys::restricted()][$field] ?? null;
        });
        $helper = $this->createMock(PaymentHelper::class);
        $helper->method('getMethodInstance')->willReturn($method);

        $transport = $this->createMock(HttpTransport::class);
        $transport->method('send')->willReturnCallback(function (string $method, string $path) use ($lookUp) {
            $this->sent[] = "$method $path";

            return $method === 'GET' ? $lookUp : [
                'status' => 200,
                'body' => '{"status":true,"data":{"authorization_url":"https://checkout.paystack.com/abc123"}}',
                'error' => null,
                'errno' => 0,
            ];
        });

        return new PaystackApiClient($helper, null, $transport);
    }

    /**
     * @return array<string, array{0: string}> paystackFailureProvider() cases
     */
    public static function refusedLookUpProvider(): array
    {
        return [
            'unauthorised' => ['refused key'],
            'missing permission' => ['scope refusal'],
            'another 403' => ['another 403'],
        ];
    }

    /**
     * @dataProvider refusedLookUpProvider
     */
    public function testAKeyThatCannotConfirmThePaymentSendsNobodyToPay(string $failure): void
    {
        $lookUp = self::paystackFailureProvider()[$failure][0];
        [$controller, $order] = $this->createFailingController($this->clientWithLookUp($lookUp));
        $this->redirect->expects($this->never())->method('setUrl');
        $order->expects($this->once())
            ->method('addStatusToHistory')
            ->with('pending', "Paystack: the payment could not be started. See the store's log.");
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $controller->execute();

        $this->assertSame(['POST /transaction/initialize', 'GET /transaction/verify/000000001'], $this->sent);
        $this->assertSame([self::START_FAILED], $this->failureWrites);
        $this->assertSame(['checkout/onepage/failure'], $this->redirects);
        $this->assertNoCredentialIn($this->lines);
    }

    /**
     * @return array<string, array{0: array}> What HttpTransport::send() returns
     */
    public static function passingLookUpProvider(): array
    {
        $answer = function (int $status, string $body): array {
            return ['status' => $status, 'body' => $body, 'error' => null, 'errno' => 0];
        };

        return [
            'timed out' => [['status' => 0, 'body' => '', 'error' => 'Operation timed out', 'errno' => 28]],
            'rate limited' => [$answer(429, '{"status":false,"message":"Too many requests"}')],
            'server error' => [$answer(500, '{"status":false,"message":"Server error"}')],
            'unreadable answer' => [$answer(200, '<html></html>')],
        ];
    }

    /**
     * @dataProvider passingLookUpProvider
     */
    public function testAPassingLookUpFailureStillSendsTheCustomerToPay(array $lookUp): void
    {
        [$controller, $order] = $this->createFailingController($this->clientWithLookUp($lookUp));
        $this->redirect->expects($this->once())->method('setUrl')->with('https://checkout.paystack.com/abc123');
        $order->expects($this->never())->method('addStatusToHistory');

        $controller->execute();

        $this->assertCount(2, $this->sent);
        $this->assertSame([], $this->failureWrites);
        $this->assertSame([], $this->redirects);
        $this->assertCount(1, $this->lines);
        $this->assertSame('warning', $this->lines[0][0]);
        $this->assertSame('Paystack setup: could not check the new transaction', $this->lines[0][1]);
    }

    public function testAFaultWhileCheckingTheTransactionStillSendsTheCustomerToPay(): void
    {
        $client = $this->createMock(PaystackApiClient::class);
        $client->method('initializeTransaction')->willReturn(
            (object) ['data' => (object) ['authorization_url' => 'https://checkout.paystack.com/abc123']]
        );
        $client->method('lookUpTransaction')->willThrowException(new \TypeError('boom'));
        [$controller, $order] = $this->createFailingController($client);
        $this->redirect->expects($this->once())->method('setUrl')->with('https://checkout.paystack.com/abc123');
        $order->expects($this->never())->method('addStatusToHistory');

        $controller->execute();

        $this->assertSame([], $this->failureWrites);
        $this->assertSame(
            [['warning', 'Paystack setup: could not check the new transaction', ['error' => 'boom']]],
            $this->lines
        );
    }

    public function testAnyOtherFailureIsLoggedByItsMessageAlone(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $this->recordLines($logger);
        $controller = $this->createController(null, $logger);
        $this->primeOrder(5000.00, 'NGN');
        $this->transactionValidator->method('expectedSubunits')->willThrowException(new \RuntimeException('boom'));

        $controller->execute();

        $this->assertSame([['error', 'Paystack setup failed', ['error' => 'boom']]], $this->lines);
    }
}
