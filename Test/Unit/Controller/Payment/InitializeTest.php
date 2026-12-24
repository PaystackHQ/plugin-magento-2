<?php

namespace Pstk\Paystack\Test\Unit\Controller\Payment;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Event\Manager as EventManager;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Magento\Framework\View\Result\PageFactory;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\MethodInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Test\Unit\Fixture\ClientWithStoreModes;
use Pstk\Paystack\Test\Unit\Fixture\FailsAtPaystack;
use Psr\Log\LoggerInterface;
use Pstk\Paystack\Controller\Payment\Initialize;
use Pstk\Paystack\Gateway\Exception\ApiException;
use Pstk\Paystack\Gateway\PaystackApiClient;
use Pstk\Paystack\Gateway\Validator\TransactionValidator;
use Pstk\Paystack\Model\Payment\Paystack;
use Pstk\Paystack\Model\PaymentSettlement;
use Pstk\Paystack\Model\Ui\ConfigProvider;
use Pstk\Paystack\Model\WebhookOrderResolver;

class InitializeTest extends TestCase
{
    use ClientWithStoreModes;
    use FailsAtPaystack;

    private const ACCESS_CODE = 'ac_do_not_log_me';

    private const PROTECT_CODE = 'protect_do_not_log_me';

    private const IN_PROGRESS = 'Your payment may still be going through, so we have kept your order. '
        . 'If you approved or sent it, please do not pay again and wait for the confirmation email. '
        . 'If you did not, you can place a new order.';

    /** @var array Order getters and their values; change before execute() */
    private $order;

    /** @var array */
    private $params = ['order_id' => '7'];

    /** @var array */
    private $config = ['integration_type' => 'inline'];

    /** @var array Website id by store id */
    private $websites = [1 => 1, 2 => 2];

    /** @var \Throwable|null */
    private $storeFailure;

    /** @var string[] Outside calls, in order */
    private $events = [];

    /** @var array The params of each initialize call */
    private $sent = [];

    /** @var callable(array): object */
    private $onInitialize;

    /** @var array What Paystack holds: look-up answer (object or Throwable) by reference */
    private $known = [];

    /** @var object|\Throwable Look-up answer for a transaction once it is created */
    private $created;

    /** @var array|\Throwable|null What register() answers; null settles */
    private $registration;

    /** @var array */
    private $registered = [];

    /** @var array */
    private $dispatched = [];

    /** @var \Throwable|null */
    private $dispatchFailure;

    /** @var object|\Throwable|null What the repository returns; null is the same order */
    private $stored;

    /** @var array Every logger call as [level, message, context] */
    private $logged = [];

    /** @var array */
    private $headers = [];

    /** @var bool */
    private $testMode = true;

    /** @var MockObject|Order */
    private $orderMock;

    /** @var array additional_information of the order's payment */
    private $additional = [];

    /** @var array What each payment save was given, and what had happened by then */
    private $saved = [];

    /** @var \Throwable|null */
    private $saveFailure;

    /** @var float The controller's clock, in seconds */
    private $clock = 0.0;

    /** @var float[] Seconds each look-up takes, in order; none once used up */
    private $lookUpTakes = [];

    /** @var int[] The limit given to each look-up, in order */
    private $timeouts = [];

    /**
     * A payment whose additional_information lives in the given array.
     */
    private function paymentOver(array &$additional): Payment
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturnCallback(function () {
            return $this->order['method'];
        });
        $payment->method('getAdditionalInformation')->willReturnCallback(function ($key = null) use (&$additional) {
            return $additional[$key] ?? null;
        });
        $payment->method('setAdditionalInformation')->willReturnCallback(
            function ($key, $value = null) use (&$additional, $payment) {
                $additional[$key] = $value;
                return $payment;
            }
        );

        return $payment;
    }

    /** As left by an earlier start: an access code may have been given out */
    private function startedBefore(): void
    {
        $this->additional['paystack_inline_started'] = true;
    }

    protected function setUp(): void
    {
        $payment = $this->paymentOver($this->additional);

        $address = $this->createMock(Address::class);
        $address->method('getStreet')->willReturn(['12 Broad Street', 'Suite 4', 'ignored']);
        $address->method('getPostcode')->willReturn('100001');
        $address->method('getCity')->willReturn('Lagos');
        $address->method('getCountryId')->willReturn('NG');
        $address->method('getTelephone')->willReturn('08030000000');

        $this->order = [
            'getId' => 7,
            'getEntityId' => 7,
            'getStoreId' => 1,
            'getState' => Order::STATE_NEW,
            'getBaseTotalDue' => 5000.00,
            'getTotalPaid' => null,
            'getGrandTotal' => 5000.00,
            'getOrderCurrencyCode' => 'NGN',
            'getCustomerEmail' => 'john@example.com',
            'getIncrementId' => '000000007',
            'getQuoteId' => 42,
            'getProtectCode' => self::PROTECT_CODE,
            'getBillingAddress' => $address,
            'method' => Paystack::CODE,
        ];

        $this->orderMock = $this->createMock(Order::class);
        foreach (array_keys($this->order) as $getter) {
            if ($getter === 'method') {
                continue;
            }
            $this->orderMock->method($getter)->willReturnCallback(function () use ($getter) {
                return $this->order[$getter];
            });
        }
        $this->orderMock->method('getPayment')->willReturn($payment);
        $this->orderMock->expects($this->never())->method('save');

        $this->onInitialize = function (array $params) {
            $this->known[$params['reference']] = $this->created;

            return $this->initialized($params['reference']);
        };
        $this->created = $this->verified();
    }

    /** @var PaystackApiClient|null Used instead of the stubbed client when set */
    private $realClient;

    private function createController(): Initialize
    {
        $session = $this->createMock(CheckoutSession::class);
        $session->method('getLastRealOrder')->willReturn($this->orderMock);
        // Nothing is stored in or read from the session.
        $session->expects($this->never())->method('__call');
        $session->expects($this->never())->method('getData');
        $session->expects($this->never())->method('writeClose');

        $client = $this->createMock(PaystackApiClient::class);
        $client->expects($this->never())->method('verifyTransaction');
        $client->method('isOrderInTestMode')->willReturnCallback(function () {
            return $this->testMode;
        });
        $client->method('initializeTransaction')->willReturnCallback(function (array $params) {
            $this->events[] = 'initialize';
            $this->sent[] = $params;
            return ($this->onInitialize)($params);
        });
        $client->method('lookUpTransaction')->willReturnCallback(function (string $reference, int $timeout = 5) {
            $this->events[] = "lookUp:$reference";
            $this->timeouts[] = $timeout;
            $this->clock += array_shift($this->lookUpTakes) ?? 0.0;
            $answer = $this->known[$reference]
                ?? new ApiException('Transaction reference not found', 400, null, 'transaction_not_found');
            if ($answer instanceof \Throwable) {
                throw $answer;
            }
            return $answer;
        });

        $settlement = $this->createMock(PaymentSettlement::class);
        $settlement->method('register')->willReturnCallback(function (...$args) {
            $this->registered[] = $args;
            if ($this->registration instanceof \Throwable) {
                throw $this->registration;
            }
            return $this->registration
                ?? ['reason' => null, 'order' => $this->orderMock, 'historyRecorded' => false];
        });

        $events = $this->createMock(EventManager::class);
        $events->method('dispatch')->willReturnCallback(function (...$args) {
            $this->dispatched[] = $args;
            if ($this->dispatchFailure) {
                throw $this->dispatchFailure;
            }
        });

        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->expects($this->never())->method('save');
        $repository->method('get')->willReturnCallback(function () {
            $this->events[] = 'reload';
            if ($this->stored instanceof \Throwable) {
                throw $this->stored;
            }
            return $this->stored ?? $this->orderMock;
        });

        $request = $this->createMock(HttpRequest::class);
        $request->method('getParam')->willReturnCallback(function ($name) {
            return $this->params[$name] ?? null;
        });

        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->with(ResultFactory::TYPE_JSON)->willReturnCallback(function () {
            $json = $this->createMock(Json::class);
            $json->method('setData')->willReturnCallback(function ($data) use ($json) {
                $this->answer = $data;
                return $json;
            });
            $json->method('setHeader')->willReturnCallback(function ($name, $value) use ($json) {
                $this->headers[$name] = $value;
                return $json;
            });
            $json->expects($this->never())->method('setHttpResponseCode');
            return $json;
        });

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);

        $method = $this->createMock(MethodInterface::class);
        $method->method('getConfigData')->willReturnCallback(function ($field) {
            return $this->config[$field] ?? null;
        });
        $paymentHelper = $this->createMock(PaymentHelper::class);
        $paymentHelper->method('getMethodInstance')->with(Paystack::CODE)->willReturn($method);

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(function ($storeId = null) {
            if ($this->storeFailure) {
                throw $this->storeFailure;
            }
            $store = $this->createMock(Store::class);
            $store->method('getWebsiteId')->willReturn((string) $this->websites[$storeId ?? 1]);
            $store->method('getBaseUrl')->willReturn('https://shop.example.com/');
            return $store;
        });

        $logger = $this->createMock(LoggerInterface::class);
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $level) {
            $logger->method($level)->willReturnCallback(function ($message, array $context = []) use ($level) {
                $this->logged[] = [$level, (string) $message, $context];
            });
        }

        $payments = $this->createMock(OrderPaymentRepositoryInterface::class);
        $payments->method('save')->willReturnCallback(function ($saved) {
            $this->saved[] = [
                'payment' => $saved,
                'mark' => $saved->getAdditionalInformation('paystack_inline_started'),
                'events' => $this->events,
                'answer' => $this->answer,
            ];
            if ($this->saveFailure) {
                throw $this->saveFailure;
            }
            return $saved;
        });

        $controller = new ClockedInitialize(
            $context,
            $this->createMock(PageFactory::class),
            $repository,
            $this->createMock(Order::class),
            $session,
            $paymentHelper,
            $this->createMock(MessageManager::class),
            $this->createMock(ConfigProvider::class),
            $storeManager,
            $events,
            $request,
            $logger,
            $this->realClient ?? $client,
            new TransactionValidator($this->createMock(LoggerInterface::class)),
            $settlement,
            $this->createMock(WebhookOrderResolver::class),
            $payments
        );
        $controller->clock = function (): float {
            return $this->clock;
        };

        return $controller;
    }

    /** @var array The JSON payload of the last execute() */
    private $answer;

    /**
     * Every run is also held to the rules no path may break: neither the access code
     * nor the protect code logged, and nothing but scalars in a log context.
     */
    private function answer(): array
    {
        $this->events = [];
        $this->answer = null;
        $this->createController()->execute();

        foreach ($this->logged as [, $message, $context]) {
            foreach ($context as $value) {
                $this->assertFalse(is_object($value) || is_array($value), "Only scalars in: $message");
            }
            $this->assertStringNotContainsString(self::ACCESS_CODE, $message . json_encode($context));
            $this->assertStringNotContainsString(self::PROTECT_CODE, $message . json_encode($context));
        }
        $this->assertSame('no-store', $this->headers['Cache-Control']);

        return $this->answer;
    }

    /** The n-th reference of the order as it is set up now */
    private function reference(int $n, string $stem = '000000007'): string
    {
        $hash = hash('sha256', $this->order['getEntityId'] . '|' . $this->order['getProtectCode'] . '|' . $n);

        return $stem . '-' . substr($hash, 0, 16);
    }

    private function initialized(string $reference): object
    {
        return (object) ['status' => true, 'data' => (object) [
            'access_code' => self::ACCESS_CODE,
            'reference' => $reference,
            'authorization_url' => 'https://checkout.paystack.com/' . self::ACCESS_CODE,
        ]];
    }

    private function verified(array $data = []): object
    {
        return (object) ['data' => (object) array_merge(
            ['status' => 'abandoned', 'currency' => 'NGN', 'amount' => 500000, 'requested_amount' => 500000],
            $data
        )];
    }

    private function assertOutcomeWithMessage(string $outcome, array $answer): void
    {
        $this->assertSame(['outcome', 'message'], array_keys($answer));
        $this->assertSame($outcome, $answer['outcome']);
        $this->assertNotSame('', $answer['message']);
    }

    private function assertNothingStarted(): void
    {
        $this->assertSame([], $this->events);
    }

    public function testItIsAPostOnlyAction(): void
    {
        $this->assertInstanceOf(HttpPostActionInterface::class, $this->createController());
    }

    public function testAPayableOrderIsReadyUnderItsFirstReference(): void
    {
        $answer = $this->answer();
        $reference = $this->reference(1);

        $this->assertSame([
            'outcome' => 'ready',
            'access_code' => self::ACCESS_CODE,
            'reference' => $reference,
            'quote_id' => '42',
        ], $answer);

        $sent = $this->sent[0];
        $this->assertEqualsCanonicalizing(
            ['email', 'reference', 'metadata', 'amount', 'currency'],
            array_keys($sent)
        );
        $this->assertSame($reference, $sent['reference']);
        $this->assertSame('john@example.com', $sent['email']);
        $this->assertSame(500000, $sent['amount']);
        $this->assertSame('NGN', $sent['currency']);
        $this->assertSame([
            'quoteId' => '42',
            'orderId' => '7',
            'referrer' => 'https://shop.example.com/',
            'custom_fields' => [
                ['display_name' => 'QuoteId', 'variable_name' => 'quote id', 'value' => '42'],
                ['display_name' => 'Address', 'variable_name' => 'address', 'value' => '12 Broad Street, Suite 4'],
                ['display_name' => 'Postal Code', 'variable_name' => 'postal_code', 'value' => '100001'],
                ['display_name' => 'City', 'variable_name' => 'city', 'value' => 'Lagos, NG'],
                ['display_name' => 'Phone', 'variable_name' => 'phone', 'value' => '08030000000'],
                ['display_name' => 'Plugin', 'variable_name' => 'plugin', 'value' => 'magento-2'],
            ],
        ], $sent['metadata']);
        $this->assertSame(['initialize', "lookUp:$reference", 'reload'], $this->events);
    }

    public function testRepeatStartsUseTheNextReferenceAndTheFourthStops(): void
    {
        foreach ([1, 2, 3] as $n) {
            $this->assertSame($this->reference($n), $this->answer()['reference']);
        }

        $answer = $this->answer();

        $this->assertOutcomeWithMessage('stop', $answer);
        $this->assertNotSame(self::IN_PROGRESS, $answer['message']);
        $this->assertSame(
            ['lookUp:' . $this->reference(1), 'lookUp:' . $this->reference(2), 'lookUp:' . $this->reference(3)],
            $this->events
        );
        $this->assertCount(3, $this->sent);
    }

    public function testTheReferenceIsStableForOneOrderAndDiffersPerOrderAndProtectCode(): void
    {
        $first = $this->answer()['reference'];
        $this->known = $this->additional = [];
        $this->assertSame($first, $this->answer()['reference']);

        $references = [$first];
        foreach ([['getEntityId' => 8, 'getId' => 8], ['getProtectCode' => 'another']] as $change) {
            $this->order = array_merge($this->order, $change);
            $this->params = ['order_id' => (string) $this->order['getEntityId']];
            $this->known = $this->additional = [];
            $references[] = $this->answer()['reference'];
        }

        $this->assertCount(3, array_unique($references));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function orderNumberProvider(): array
    {
        return [
            'slashes' => ['ORD/2026/0007', 'ORD-2026-0007'],
            'hash' => ['#1007', '-1007'],
            'underscore and space' => ['INV_10 1', 'INV-10-1'],
        ];
    }

    /**
     * @dataProvider orderNumberProvider
     */
    public function testAnyOrderNumberMakesAUsableReference(string $incrementId, string $stem): void
    {
        $this->order['getIncrementId'] = $incrementId;

        $reference = $this->answer()['reference'];

        $this->assertSame($this->reference(1, $stem), $reference);
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9-]+\z/', $reference);
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function noProtectCodeProvider(): array
    {
        return ['absent' => [null], 'empty' => ['']];
    }

    /**
     * @dataProvider noProtectCodeProvider
     */
    public function testAnOrderWithoutAProtectCodeIsNeverGivenAGuessableReference(?string $protectCode): void
    {
        $this->startedBefore();
        $this->order['getProtectCode'] = $protectCode;

        $this->assertOutcomeWithMessage('restart', $this->answer());
        $this->assertNothingStarted();
        $this->assertSame('error', $this->logged[0][0]);
        $this->assertStringContainsString('no protect code', $this->logged[0][2]['error']);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function unknownReferenceProvider(): array
    {
        return ['bad request' => [400], 'not found' => [404]];
    }

    /**
     * @dataProvider unknownReferenceProvider
     */
    public function testAReferencePaystackDoesNotKnowIsFree(int $code): void
    {
        $this->startedBefore();
        $this->known[$this->reference(1)] = $this->verified();
        $this->known[$this->reference(2)] = new ApiException(
            'Transaction reference not found',
            $code,
            null,
            'transaction_not_found'
        );

        $this->assertSame($this->reference(2), $this->answer()['reference']);
    }

    public function testAStartedOrderWhoseFirstReferenceIsNotKnownStartsNothing(): void
    {
        $this->startedBefore();

        $this->assertOutcomeWithMessage('restart', $this->answer());
        $this->assertSame(['lookUp:' . $this->reference(1)], $this->events);
        $this->assertSame([], $this->sent);
        $this->assertSame('warning', $this->logged[0][0]);
    }

    /**
     * @return array<string, array{0: \Throwable}>
     */
    public static function unansweredProvider(): array
    {
        return [
            'no connection' => [new ApiException('timed out', 0)],
            'bad key' => [new ApiException('Invalid key', 401)],
            'rate limited' => [new ApiException('Too many requests', 429)],
            'server error' => [new ApiException('Server error', 500)],
            'not from the gateway' => [new \TypeError('internal detail')],
            'another error with that code' => [new \RuntimeException('internal detail', 404)],
            'bad request without a body code' => [new ApiException('Bad request', 400)],
            'not found without a body code' => [new ApiException('Not found', 404)],
            'forbidden' => [new ApiException('Forbidden', 403)],
            'another body code' => [new ApiException('Not found', 404, null, 'resource_not_found')],
        ];
    }

    /**
     * @dataProvider unansweredProvider
     */
    public function testAnUnansweredLookUpStartsNothing(\Throwable $failure): void
    {
        $this->startedBefore();
        $this->known[$this->reference(1)] = $failure;

        $this->assertOutcomeWithMessage('restart', $this->answer());
        $this->assertSame(['lookUp:' . $this->reference(1)], $this->events);
        $this->assertSame('warning', $this->logged[0][0]);
        $this->assertSame($failure->getMessage(), $this->logged[0][2]['error']);
    }

    /**
     * @return array<string, array{0: object}>
     */
    public static function statuslessProvider(): array
    {
        return [
            'no data' => [(object) []],
            'data is a string' => [(object) ['data' => 'nope']],
            'no status' => [(object) ['data' => (object) []]],
            'empty status' => [(object) ['data' => (object) ['status' => '']]],
            'status is not a string' => [(object) ['data' => (object) ['status' => 1]]],
        ];
    }

    /**
     * @dataProvider statuslessProvider
     */
    public function testAnAnswerWithoutAStatusIsNoAnswer(object $response): void
    {
        $this->startedBefore();
        $this->known[$this->reference(1)] = $response;

        $this->assertOutcomeWithMessage('restart', $this->answer());
        $this->assertSame(['lookUp:' . $this->reference(1)], $this->events);
        $this->assertSame([], $this->sent);
        $this->assertSame('warning', $this->logged[0][0]);
    }

    public function testTheWalkSharesOneTimeBudget(): void
    {
        $this->startedBefore();
        $this->known[$this->reference(1)] = $this->verified();
        $this->known[$this->reference(2)] = $this->verified();
        $this->lookUpTakes = [1.5, 1.5];

        $this->assertSame($this->reference(3), $this->answer()['reference']);
        // The last one checks the new charge and is not part of the walk.
        $this->assertSame([4, 2, 1, 5], $this->timeouts);
    }

    /**
     * @return array<string, array{0: array, 1: string}>
     */
    public static function outOfTimeProvider(): array
    {
        return [
            'nothing found' => [['status' => 'abandoned'], 'restart'],
            'one in progress' => [['status' => 'pending'], 'stop'],
        ];
    }

    /**
     * @dataProvider outOfTimeProvider
     */
    public function testRunningOutOfTimeIsNoAnswer(array $first, string $outcome): void
    {
        $this->startedBefore();
        $this->known[$this->reference(1)] = $this->verified($first);
        $this->lookUpTakes = [3.25];

        $this->assertOutcomeWithMessage($outcome, $this->answer());
        $this->assertSame([4], $this->timeouts);
        $this->assertSame([], $this->sent);
        $this->assertStringContainsString('No time left', $this->logged[0][2]['error']);
    }

    public function testTheRealClockCountsSeconds(): void
    {
        $now = new \ReflectionMethod(Initialize::class, 'now');
        $controller = (new \ReflectionClass(Initialize::class))->newInstanceWithoutConstructor();

        $before = $now->invoke($controller);
        usleep(20000);
        $passed = $now->invoke($controller) - $before;

        $this->assertGreaterThan(0.01, $passed);
        $this->assertLessThan(1.0, $passed);
    }

    public function testAnOrderNeverStartedIsNotLookedUpBeforeItsTransactionIsCreated(): void
    {
        // Paystack would call this one paid; asking is left to Recreate.
        $this->known[$this->reference(1)] = $this->verified(['status' => 'success']);

        $this->answer();

        $this->assertSame('initialize', $this->events[0]);
        $this->assertSame($this->reference(1), $this->sent[0]['reference']);
        $this->assertSame([], $this->registered);
    }

    public function testTheMarkIsSavedOnTheReloadedPaymentBeforeTheAccessCodeIsGivenOut(): void
    {
        $additional = [];
        $payment = $this->paymentOver($additional);
        $fresh = $this->createMock(Order::class);
        $getters = ['getId', 'getEntityId', 'getStoreId', 'getState', 'getBaseTotalDue', 'getQuoteId', 'getIncrementId'];
        foreach ($getters as $getter) {
            $fresh->method($getter)->willReturn($this->order[$getter]);
        }
        $fresh->method('getPayment')->willReturn($payment);
        $fresh->expects($this->never())->method('save');
        $this->stored = $fresh;

        $this->assertSame('ready', $this->answer()['outcome']);

        $this->assertCount(1, $this->saved);
        $this->assertSame($payment, $this->saved[0]['payment']);
        $this->assertTrue($this->saved[0]['mark']);
        $this->assertNull($this->saved[0]['answer']);
        $this->assertSame(
            ['initialize', 'lookUp:' . $this->reference(1), 'reload'],
            $this->saved[0]['events']
        );
        $this->assertSame([], $this->additional, 'The order loaded before the calls is left alone');
    }

    public function testAnOrderAlreadyMarkedIsNotSavedAgain(): void
    {
        $this->startedBefore();
        $this->known[$this->reference(1)] = $this->verified();

        $this->assertSame('ready', $this->answer()['outcome']);
        $this->assertSame([], $this->saved);
    }

    /**
     * @dataProvider laterFailureProvider
     */
    public function testNoAccessCodeIsGivenOutWithoutASavedMark(\Throwable $failure): void
    {
        $this->saveFailure = $failure;

        $answer = $this->answer();

        $this->assertOutcomeWithMessage('restart', $answer);
        $this->assertStringNotContainsString(self::ACCESS_CODE, json_encode($answer));
        $this->assertCount(1, $this->saved);
        $this->assertSame('error', $this->logged[0][0]);
        $this->assertStringContainsString('could not record that the payment was started', $this->logged[0][1]);
        $this->assertSame('database', $this->logged[0][2]['error']);
    }

    /**
     * @return array<string, array{0: array, 1: string, 2: string}>
     */
    public static function liveBeforeAnUnansweredProvider(): array
    {
        return [
            'abandoned' => [
                ['status' => 'abandoned'],
                'restart',
                'We could not start your Paystack payment. Please try again '
                    . 'or contact support if the problem continues.',
            ],
            'pending' => [['status' => 'pending'], 'stop', self::IN_PROGRESS],
        ];
    }

    /**
     * @dataProvider liveBeforeAnUnansweredProvider
     */
    public function testALaterUnansweredLookUpStartsNothing(array $first, string $outcome, string $message): void
    {
        $this->startedBefore();
        $this->known[$this->reference(1)] = $this->verified($first);
        $this->known[$this->reference(2)] = new ApiException('Server error', 500);

        $this->assertSame(['outcome' => $outcome, 'message' => $message], $this->answer());
        $this->assertSame([], $this->sent);
    }

    public function testAnEarlierPaymentIsSettledInsteadOfStartingAnother(): void
    {
        $this->startedBefore();
        $this->known[$this->reference(1)] = $paid = $this->verified(['status' => 'success']);

        $this->assertSame(['outcome' => 'paid'], $this->answer());
        $this->assertSame([], $this->sent);
        $this->assertSame([[$paid, $this->orderMock, true]], $this->registered);
        $this->assertSame(
            [['paystack_payment_verify_after', ['paystack_order' => $this->orderMock]]],
            $this->dispatched
        );
    }

    public function testALiveModeStoreSettlesInLiveMode(): void
    {
        $this->startedBefore();
        $this->testMode = false;
        $this->known[$this->reference(1)] = $this->verified(['status' => 'success']);

        $this->answer();

        $this->assertFalse($this->registered[0][2]);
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
        $this->startedBefore();
        $this->order['getStoreId'] = '3';
        $this->websites[3] = $this->websites[1];
        $this->realClient = $this->clientWithStoreModes($isCurrentInTestMode);
        $this->realClient->method('lookUpTransaction')->willReturn($this->verified(['status' => 'success']));

        $this->answer();

        $this->assertSame(!$isCurrentInTestMode, $this->registered[0][2]);
    }

    public function testTheOrderRegisterReturnsIsTheOneDispatched(): void
    {
        $this->startedBefore();
        $settled = $this->createMock(Order::class);
        $this->registration = ['reason' => null, 'order' => $settled, 'historyRecorded' => false];
        $this->known[$this->reference(1)] = $this->verified(['status' => 'success']);

        $this->answer();

        $this->assertSame($settled, $this->dispatched[0][1]['paystack_order']);
    }

    /**
     * @return array<string, array{0: array, 1: int}>
     */
    public static function paidSomewhereProvider(): array
    {
        $paid = ['status' => 'success'];

        return [
            'behind one in progress' => [[['status' => 'pending'], $paid], 2],
            'ahead of one in progress' => [[$paid, ['status' => 'pending']], 1],
            'behind two left unpaid' => [[['status' => 'abandoned'], ['status' => 'failed'], $paid], 3],
        ];
    }

    /**
     * @dataProvider paidSomewhereProvider
     */
    public function testAPaidReferenceWinsWhereverItIs(array $answers, int $lookUps): void
    {
        $this->startedBefore();
        foreach ($answers as $i => $data) {
            $this->known[$this->reference($i + 1)] = $this->verified($data);
        }

        $this->assertSame(['outcome' => 'paid'], $this->answer());
        $this->assertCount($lookUps, $this->events);
        $this->assertSame([], $this->sent);
    }

    public function testARefusedEarlierPaymentStopsWithTheReasonsMessage(): void
    {
        $this->startedBefore();
        $this->registration = [
            'reason' => TransactionValidator::REASON_AMOUNT_MISMATCH,
            'order' => $this->orderMock,
            'historyRecorded' => true,
        ];
        $this->known[$this->reference(1)] = $this->verified(['status' => 'success', 'reference' => 'x']);

        $answer = $this->answer();

        $validator = new TransactionValidator($this->createMock(LoggerInterface::class));
        $this->assertSame([
            'outcome' => 'stop',
            'message' => $validator->customerMessage(TransactionValidator::REASON_AMOUNT_MISMATCH),
        ], $answer);
        $this->assertSame([], $this->dispatched);
        $this->assertSame([], $this->sent);
        $this->assertSame(
            [
                'warning',
                'Paystack: a successful payment could not settle its order',
                [
                    'order' => '000000007',
                    'reference' => $this->reference(1),
                    'reason' => TransactionValidator::REASON_AMOUNT_MISMATCH,
                ],
            ],
            end($this->logged)
        );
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
    public function testAnEarlierPaymentThatCannotBeRegisteredStops(\Throwable $failure): void
    {
        $this->startedBefore();
        $this->registration = $failure;
        $this->known[$this->reference(1)] = $this->verified(['status' => 'success']);

        $answer = $this->answer();

        $this->assertOutcomeWithMessage('stop', $answer);
        $this->assertStringNotContainsString('database', $answer['message']);
        $this->assertSame([], $this->sent);
    }

    /**
     * @dataProvider laterFailureProvider
     */
    public function testAFailureAfterRegisteringStillCountsAsPaid(\Throwable $failure): void
    {
        $this->startedBefore();
        $this->dispatchFailure = $failure;
        $this->known[$this->reference(1)] = $this->verified(['status' => 'success']);

        $this->assertSame(['outcome' => 'paid'], $this->answer());
        $this->assertSame('error', $this->logged[0][0]);
        $this->assertSame('database', $this->logged[0][2]['error']);
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function inProgressProvider(): array
    {
        return [
            'pending' => [['status' => 'pending']],
            'bank transfer' => [['status' => 'ongoing', 'channel' => 'bank_transfer']],
            'bank app approval' => [['status' => 'abandoned', 'gateway_response' => 'Charge pending']],
        ];
    }

    /**
     * @dataProvider inProgressProvider
     */
    public function testAnEarlierPaymentStillOnItsWayStops(array $data): void
    {
        $this->startedBefore();
        $this->known[$this->reference(1)] = $this->verified($data);

        $this->assertSame(['outcome' => 'stop', 'message' => self::IN_PROGRESS], $this->answer());
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->registered);
    }

    /**
     * @return array<string, array{0: object}>
     */
    public static function leftUnpaidProvider(): array
    {
        $data = function (array $data): object {
            return (object) ['data' => (object) $data];
        };

        return [
            'card left at the bank' => [$data(['status' => 'ongoing', 'channel' => 'card'])],
            'abandoned' => [$data(['status' => 'abandoned', 'gateway_response' => 'The transaction was not completed'])],
            'failed' => [$data(['status' => 'failed'])],
        ];
    }

    /**
     * @dataProvider leftUnpaidProvider
     */
    public function testAnUnpaidTransactionLeadsToTheNextReference(object $lookUp): void
    {
        $this->startedBefore();
        $this->known[$this->reference(1)] = $lookUp;

        $this->assertSame($this->reference(2), $this->answer()['reference']);
        $this->assertSame([], $this->registered);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function missingAddressProvider(): array
    {
        return [
            'virtual order without a billing address' => [false],
            'address with every part empty' => [true],
        ];
    }

    /**
     * @dataProvider missingAddressProvider
     */
    public function testMissingAddressPartsDoNotStopThePayment(bool $hasAddress): void
    {
        $address = null;
        if ($hasAddress) {
            $address = $this->createMock(Address::class);
            $address->method('getStreet')->willReturn(['']);
        }
        $this->order['getBillingAddress'] = $address;

        $this->assertSame('ready', $this->answer()['outcome']);
        $this->assertSame(
            ['42', '', '', '', '', 'magento-2'],
            array_column($this->sent[0]['metadata']['custom_fields'], 'value')
        );
    }

    public function testNoOrderStops(): void
    {
        $this->order['getId'] = null;

        $this->assertOutcomeWithMessage('stop', $this->answer());
        $this->assertNothingStarted();
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function otherOrderIdProvider(): array
    {
        return ['another order' => ['8'], 'padded' => ['07'], 'array' => [['7']]];
    }

    /**
     * @param mixed $posted
     * @dataProvider otherOrderIdProvider
     */
    public function testAnotherTabsOrderStops($posted): void
    {
        $this->params = ['order_id' => $posted];

        $this->assertOutcomeWithMessage('stop', $this->answer());
        $this->assertNothingStarted();
    }

    public function testAnotherTabsOrderStopsEvenWhenThisOneIsPaid(): void
    {
        $this->params = ['order_id' => '8'];
        $this->order['getState'] = Order::STATE_PROCESSING;
        $this->order['getBaseTotalDue'] = 0.0;
        $this->order['getTotalPaid'] = 5000.00;

        $this->assertOutcomeWithMessage('stop', $this->answer());
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function missingOrderIdProvider(): array
    {
        return ['absent' => [[]], 'empty' => [['order_id' => '']]];
    }

    /**
     * @dataProvider missingOrderIdProvider
     */
    public function testAMissingOrderIdIsAccepted(array $params): void
    {
        $this->params = $params;

        $this->assertSame('ready', $this->answer()['outcome']);
    }

    /**
     * @return array<string, array{0: int|null}>
     */
    public static function otherWebsiteProvider(): array
    {
        return ['another website' => [2], 'order without a store' => [null]];
    }

    /**
     * @dataProvider otherWebsiteProvider
     */
    public function testAnOrderFromAnotherWebsiteStops(?int $storeId): void
    {
        $this->order['getStoreId'] = $storeId;

        $this->assertOutcomeWithMessage('stop', $this->answer());
        $this->assertNothingStarted();
    }

    public function testAnotherStoreOfTheSameWebsiteIsAccepted(): void
    {
        $this->websites[2] = 1;
        $this->order['getStoreId'] = 2;

        $this->assertSame('ready', $this->answer()['outcome']);
    }

    public function testAnOrderPaidByAnotherMethodStops(): void
    {
        $this->order['method'] = 'checkmo';

        $this->assertOutcomeWithMessage('stop', $this->answer());
        $this->assertNothingStarted();
    }

    public function testARedirectStoreAsksForARestart(): void
    {
        $this->config['integration_type'] = 'standard';

        $this->assertOutcomeWithMessage('restart', $this->answer());
        $this->assertNothingStarted();
    }

    public function testAnUnknownIntegrationTypeIsNotInline(): void
    {
        $this->config['integration_type'] = 'hosted';

        $this->assertOutcomeWithMessage('restart', $this->answer());
        $this->assertNothingStarted();
    }

    public function testARedirectStoreStillStopsForAnOrderThatCannotBePaid(): void
    {
        $this->config['integration_type'] = 'standard';
        $this->order['getState'] = Order::STATE_HOLDED;

        $this->assertOutcomeWithMessage('stop', $this->answer());
    }

    public function testAnUnsetIntegrationTypeMeansInline(): void
    {
        $this->config = [];

        $this->assertSame('ready', $this->answer()['outcome']);
    }

    /**
     * @return array<string, array{0: string, 1: float, 2: float|null}>
     */
    public static function notPayableProvider(): array
    {
        return [
            'held, unpaid' => [Order::STATE_HOLDED, 5000.00, null],
            'cancelled, unpaid' => [Order::STATE_CANCELED, 5000.00, null],
            'cancelled after a payment' => [Order::STATE_CANCELED, 0.0, 5000.00],
            'refunded and closed' => [Order::STATE_CLOSED, 0.0, 5000.00],
            'nothing due and nothing paid' => [Order::STATE_NEW, 0.0, 0.0],
        ];
    }

    /**
     * @dataProvider notPayableProvider
     */
    public function testAnOrderThatCannotTakeAPaymentStops(string $state, float $due, ?float $paid): void
    {
        $this->order['getState'] = $state;
        $this->order['getBaseTotalDue'] = $due;
        $this->order['getTotalPaid'] = $paid;

        $this->assertOutcomeWithMessage('stop', $this->answer());
        $this->assertNothingStarted();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paidStateProvider(): array
    {
        return ['processing' => [Order::STATE_PROCESSING], 'complete' => [Order::STATE_COMPLETE]];
    }

    /**
     * @dataProvider paidStateProvider
     */
    public function testAPaidOrderGoesToSuccess(string $state): void
    {
        $this->order['getState'] = $state;
        $this->order['getBaseTotalDue'] = 0.0;
        $this->order['getTotalPaid'] = '5000.0000';

        $this->assertSame(['outcome' => 'paid'], $this->answer());
        $this->assertNothingStarted();
    }

    /**
     * @return array<string, array{0: \Throwable}>
     */
    public static function startFailureProvider(): array
    {
        return [
            'refused or timed out' => [new ApiException('Currency not supported by merchant')],
            'unexpected' => [new \TypeError('internal detail')],
        ];
    }

    /**
     * @dataProvider startFailureProvider
     */
    public function testAFailedStartAsksForARestart(\Throwable $failure): void
    {
        $this->onInitialize = function () use ($failure) {
            throw $failure;
        };

        $answer = $this->answer();

        $this->assertOutcomeWithMessage('restart', $answer);
        $this->assertStringNotContainsString($failure->getMessage(), $answer['message']);
        $this->assertSame('error', $this->logged[0][0]);
        $this->assertSame($failure->getMessage(), $this->logged[0][2]['error']);
    }

    /**
     * @return array<string, array{0: \Throwable}>
     */
    public static function beforeTheChecksProvider(): array
    {
        return [
            'exception' => [new \RuntimeException('internal detail')],
            'type error' => [new \TypeError('internal detail')],
        ];
    }

    /**
     * @dataProvider beforeTheChecksProvider
     */
    public function testAFailureBeforeTheChecksPassStops(\Throwable $failure): void
    {
        $this->storeFailure = $failure;

        $answer = $this->answer();

        $this->assertOutcomeWithMessage('stop', $answer);
        $this->assertStringNotContainsString('internal detail', $answer['message']);
        $this->assertNothingStarted();
    }

    /**
     * @return array<string, array{0: float|null, 1: string|null}>
     */
    public static function unusableOrderProvider(): array
    {
        return [
            'no currency' => [5000.00, null],
            'no total' => [null, 'NGN'],
            'zero total' => [0.00, 'NGN'],
        ];
    }

    /**
     * @dataProvider unusableOrderProvider
     */
    public function testAnOrderWithoutCurrencyOrTotalIsNotSent(?float $total, ?string $currency): void
    {
        $this->order['getGrandTotal'] = $total;
        $this->order['getOrderCurrencyCode'] = $currency;

        $this->assertOutcomeWithMessage('restart', $this->answer());
        $this->assertSame([], $this->sent);
    }

    /**
     * @return array<string, array{0: array|string|null}>
     */
    public static function malformedResponseProvider(): array
    {
        $ours = '{ours}';

        return [
            'empty' => [null],
            'data is a string' => ['nope'],
            'no access code' => [['reference' => $ours]],
            'empty access code' => [['access_code' => '', 'reference' => $ours]],
            'numeric access code' => [['access_code' => 5, 'reference' => $ours]],
            'access code is an array' => [['access_code' => ['x'], 'reference' => $ours]],
            'no reference' => [['access_code' => self::ACCESS_CODE]],
            'another reference' => [['access_code' => self::ACCESS_CODE, 'reference' => 'ref_other']],
            'numeric reference' => [['access_code' => self::ACCESS_CODE, 'reference' => 9]],
        ];
    }

    /**
     * @param array|string|null $data
     * @dataProvider malformedResponseProvider
     */
    public function testAMalformedResponseIsNeverPassedOn($data): void
    {
        $this->onInitialize = function (array $params) use ($data) {
            if (is_array($data) && ($data['reference'] ?? null) === '{ours}') {
                $data['reference'] = $params['reference'];
            }

            return $data === null
                ? (object) []
                : (object) ['data' => is_array($data) ? (object) $data : $data];
        };

        $this->assertOutcomeWithMessage('restart', $this->answer());
        $this->assertSame(['initialize'], $this->events);
        $this->assertSame([], $this->saved);
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function differingChargeProvider(): array
    {
        return [
            'converted currency' => [['currency' => 'KES']],
            'requested amount beyond tolerance' => [['requested_amount' => 499998]],
            'no requested amount, amount short' => [['requested_amount' => null, 'amount' => 499998]],
        ];
    }

    /**
     * @dataProvider differingChargeProvider
     */
    public function testAChargeThatDiffersFromTheOrderIsNotOffered(array $data): void
    {
        $this->created = $this->verified($data);

        $this->assertOutcomeWithMessage('restart', $this->answer());
        $this->assertSame('error', $this->logged[0][0]);
        $this->assertStringContainsString('different currency or amount', $this->logged[0][1]);
    }

    /**
     * @return array<string, array{0: object|\Throwable}>
     */
    public static function acceptableLookUpProvider(): array
    {
        $data = function (array $data): object {
            return (object) ['data' => (object) $data];
        };

        return [
            'lower-case currency' => [$data(['currency' => 'ngn', 'requested_amount' => 500000])],
            'fee on top of the requested amount' => [
                $data(['currency' => 'NGN', 'requested_amount' => 500000, 'amount' => 507500]),
            ],
            'fee in the only amount' => [$data(['currency' => 'NGN', 'amount' => 507500])],
            'nothing readable' => [(object) []],
            'failed look-up' => [new ApiException('timed out')],
            'broken look-up' => [new \TypeError('unexpected')],
        ];
    }

    /**
     * @param object|\Throwable $lookUp
     * @dataProvider acceptableLookUpProvider
     */
    public function testOnlyAReadableDifferenceStopsThePayment($lookUp): void
    {
        $this->created = $lookUp;

        $this->assertSame('ready', $this->answer()['outcome']);
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function refusedKeyLookUpProvider(): array
    {
        return [
            'unauthorised' => [401, 'Invalid key'],
            'missing permission' => [403, 'Paystack refused this request: the restricted key is not allowed'],
            'another 403' => [403, 'Not allowed for this business'],
        ];
    }

    /**
     * @dataProvider refusedKeyLookUpProvider
     */
    public function testAKeyThatCannotConfirmThePaymentOffersNone(int $status, string $message): void
    {
        $this->created = new ApiException($message, $status);

        $answer = $this->answer();

        $this->assertOutcomeWithMessage('restart', $answer);
        $this->assertSame(['outcome', 'message'], array_keys($answer));
        $this->assertCount(1, $this->sent, 'The transaction was created first');
        $this->assertSame([], $this->saved);
        $this->assertSame([], $this->additional);
        $this->assertSame(
            [['error', 'Paystack initialize failed', ['order' => '000000007', 'error' => $message]]],
            $this->logged
        );
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function passingLookUpFailureProvider(): array
    {
        return ['timed out' => [0], 'rate limited' => [429], 'server error' => [500]];
    }

    /**
     * @dataProvider passingLookUpFailureProvider
     */
    public function testAPassingLookUpFailureStillOffersThePayment(int $status): void
    {
        $this->created = new ApiException('try later', $status);

        $this->assertSame('ready', $this->answer()['outcome']);
        $this->assertCount(1, $this->saved);
    }

    public function testAnOrderPaidDuringTheCallsIsNotOfferedAgain(): void
    {
        $this->onInitialize = function (array $params) {
            $this->order['getState'] = Order::STATE_PROCESSING;
            $this->order['getBaseTotalDue'] = 0.0;
            $this->order['getTotalPaid'] = 5000.00;

            return $this->initialized($params['reference']);
        };

        $this->assertSame(['outcome' => 'paid'], $this->answer());
    }

    public function testTheStoredOrderDecidesWhetherThePopupOpens(): void
    {
        $cancelled = $this->createMock(Order::class);
        $cancelled->method('getId')->willReturn(7);
        $cancelled->method('getEntityId')->willReturn(7);
        $cancelled->method('getStoreId')->willReturn(1);
        $cancelled->method('getState')->willReturn(Order::STATE_CANCELED);
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn(Paystack::CODE);
        $cancelled->method('getPayment')->willReturn($payment);
        $this->stored = $cancelled;

        $this->assertOutcomeWithMessage('stop', $this->answer());
        $this->assertSame([], $this->saved);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function unreadableOrderProvider(): array
    {
        return [
            'the reload fails' => [new \Magento\Framework\Exception\NoSuchEntityException()],
            'the reload breaks' => [new \TypeError('database')],
            'the reload returns something else' => [null],
        ];
    }

    /**
     * @dataProvider unreadableOrderProvider
     */
    public function testAnOrderThatCannotBeReloadedStops(?\Throwable $failure): void
    {
        $this->stored = $failure ?? $this->createMock(\Magento\Sales\Api\Data\OrderInterface::class);

        $this->assertOutcomeWithMessage('stop', $this->answer());
        $this->assertSame([], $this->saved);
    }

    /**
     * @dataProvider paystackFailureProvider
     */
    public function testAPaystackFailureLogsNoCredentialAndShowsTheGenericMessage(array $response): void
    {
        $this->realClient = $this->failingClient($response);
        $restart = [
            'outcome' => 'restart',
            'message' => 'We could not start your Paystack payment. Please try again or contact support if '
                . 'the problem continues.',
        ];

        // A first start fails on the POST, a repeated one on the look-up before it.
        foreach ([false, true] as $isRepeat) {
            $this->logged = [];
            if ($isRepeat) {
                $this->startedBefore();
            }

            $this->assertSame($restart, $this->answer());
            $this->assertNoCredentialIn($this->logged);
        }
    }
}

class ClockedInitialize extends Initialize
{
    /** @var \Closure */
    public $clock;

    protected function now(): float
    {
        return ($this->clock)();
    }
}
