<?php

namespace Pstk\Paystack\Test\Unit\Gateway;

use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\MethodInterface;
use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Gateway\Exception\ApiException;
use Pstk\Paystack\Gateway\HttpTransport;
use Pstk\Paystack\Gateway\PaystackApiClient;
use Pstk\Paystack\Gateway\RestrictedKey\PermissionChecker;
use Pstk\Paystack\Test\Unit\Fixture\FakeCurl;
use Pstk\Paystack\Test\Unit\Fixture\RestrictedKeys;

require_once __DIR__ . '/../Fixture/FakeCurl.php';

class PaystackApiClientRequestTest extends TestCase
{
    /** @var PaystackApiClient */
    private $client;

    /** @var PaymentHelper */
    private $helper;

    protected function setUp(): void
    {
        FakeCurl::reset();

        $method = $this->createMock(MethodInterface::class);
        $method->method('getConfigData')->willReturnCallback(function ($field) {
            return ['test_mode' => true, 'test_secret_key' => RestrictedKeys::restricted()][$field] ?? null;
        });
        $this->helper = $this->createMock(PaymentHelper::class);
        $this->helper->method('getMethodInstance')->willReturn($method);

        $this->client = new PaystackApiClient($this->helper);
    }

    private function assertCommonOptions(array $options, string $url): void
    {
        $this->assertSame($url, $options[CURLOPT_URL]);
        $this->assertTrue($options[CURLOPT_RETURNTRANSFER]);
        $this->assertSame(
            ['Authorization: Bearer ' . RestrictedKeys::restricted(), 'Content-Type: application/json'],
            $options[CURLOPT_HTTPHEADER]
        );
        $this->assertSame(30, $options[CURLOPT_TIMEOUT]);
    }

    private function refused(callable $call): ApiException
    {
        try {
            $call();
        } catch (ApiException $e) {
            $this->assertStringNotContainsString(RestrictedKeys::restricted(), $e->getMessage());
            $this->assertNull($e->getPrevious());

            return $e;
        }
        $this->fail('Expected an ApiException.');
    }

    public function testVerifySendsAGetWithoutABody(): void
    {
        FakeCurl::respond(200, '{"status":true,"data":{"reference":"a/b c"}}');

        $response = $this->client->verifyTransaction('a/b c');

        $this->assertSame('a/b c', $response->data->reference);
        $this->assertCount(1, FakeCurl::$requests);
        $options = FakeCurl::$requests[0];
        $this->assertCommonOptions($options, 'https://api.paystack.co/transaction/verify/a%2Fb%20c');
        $this->assertArrayNotHasKey(CURLOPT_POST, $options);
        $this->assertArrayNotHasKey(CURLOPT_POSTFIELDS, $options);
        $this->assertArrayNotHasKey(CURLOPT_CUSTOMREQUEST, $options);
    }

    public function testInitializeSendsAJsonPost(): void
    {
        FakeCurl::respond(200, '{"status":true,"data":{"authorization_url":"https://pay"}}');

        $response = $this->client->initializeTransaction(['amount' => 100, 'email' => 'a@b.co']);

        $this->assertSame('https://pay', $response->data->authorization_url);
        $options = FakeCurl::$requests[0];
        $this->assertCommonOptions($options, 'https://api.paystack.co/transaction/initialize');
        $this->assertTrue($options[CURLOPT_POST]);
        $this->assertSame('{"amount":100,"email":"a@b.co"}', $options[CURLOPT_POSTFIELDS]);
    }

    public function testEmptyParamsAreStillPosted(): void
    {
        FakeCurl::respond(200, '{"status":true}');

        $this->client->initializeTransaction([]);

        $this->assertTrue(FakeCurl::$requests[0][CURLOPT_POST]);
        $this->assertSame('[]', FakeCurl::$requests[0][CURLOPT_POSTFIELDS]);
    }

    public function testResponseWithoutAStatusFieldIsReturned(): void
    {
        FakeCurl::respond(200, '{"data":1}');

        $this->assertSame(1, $this->client->verifyTransaction('ref')->data);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function transportStatusProvider(): array
    {
        return ['no response' => [0], 'timed out after headers' => [200]];
    }

    /**
     * @dataProvider transportStatusProvider
     */
    public function testTransportFailureReportsTheCurlError(int $status): void
    {
        FakeCurl::fail('Operation timed out', $status);

        $e = $this->refused(function () {
            $this->client->verifyTransaction('ref');
        });

        $this->assertSame('Paystack API request failed: Operation timed out', $e->getMessage());
        $this->assertSame(0, $e->getCode());
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function unreadableBodyProvider(): array
    {
        return [
            'empty' => [502, ''],
            'html' => [200, '<html></html>'],
            'truncated' => [200, '{"status":'],
            'null' => [500, 'null'],
            'empty array' => [200, '[]'],
        ];
    }

    /**
     * @dataProvider unreadableBodyProvider
     */
    public function testUnreadableBodyIsAnInvalidResponse(int $status, string $body): void
    {
        FakeCurl::respond($status, $body);

        $e = $this->refused(function () {
            $this->client->verifyTransaction('ref');
        });

        $this->assertSame('Invalid JSON response from Paystack API', $e->getMessage());
        $this->assertSame($status, $e->getCode());
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function gatewayErrorProvider(): array
    {
        return [
            'gateway message' => [401, '{"status":false,"message":"Invalid key"}', 'Invalid key'],
            'no message' => [500, '{"status":false}', 'Paystack API request failed'],
            'error status with true flag' => [400, '{"status":true,"message":"Bad"}', 'Bad'],
            'false flag on 200' => [200, '{"status":false,"message":"Declined"}', 'Declined'],
        ];
    }

    /**
     * @dataProvider gatewayErrorProvider
     */
    public function testGatewayErrorCarriesItsMessageAndStatus(int $status, string $body, string $message): void
    {
        FakeCurl::respond($status, $body);

        $e = $this->refused(function () {
            $this->client->initializeTransaction(['amount' => 100]);
        });

        $this->assertSame($message, $e->getMessage());
        $this->assertSame($status, $e->getCode());
    }

    public function testAnInjectedTransportCarriesTheRequest(): void
    {
        $transport = $this->createMock(HttpTransport::class);
        $transport->expects($this->once())->method('send')
            ->with('POST', '/transaction/initialize', RestrictedKeys::restricted(), '{"amount":100}', 30)
            ->willReturn(['status' => 200, 'body' => '{"status":true,"data":2}', 'error' => null, 'errno' => 0]);

        $client = new PaystackApiClient($this->helper, null, $transport);

        $this->assertSame(2, $client->initializeTransaction(['amount' => 100])->data);
        $this->assertSame([], FakeCurl::$requests);
    }

    public function testVerifyAfterInitializeCarriesNothingOfThePost(): void
    {
        FakeCurl::respond(200, '{"status":true}');
        FakeCurl::respond(200, '{"status":true}');

        $this->client->initializeTransaction(['amount' => 100]);
        $this->client->verifyTransaction('ref');

        $this->assertSame(1, FakeCurl::$handles);
        $options = FakeCurl::$requests[1];
        $this->assertCommonOptions($options, 'https://api.paystack.co/transaction/verify/ref');
        $this->assertArrayNotHasKey(CURLOPT_POST, $options);
        $this->assertArrayNotHasKey(CURLOPT_POSTFIELDS, $options);
        $this->assertArrayNotHasKey(CURLOPT_FRESH_CONNECT, $options);
    }

    public function testUnencodablePayloadIsPostedEmptyAndTheRefusalReported(): void
    {
        FakeCurl::respond(400, '{"status":false,"message":"Invalid request"}');

        $e = $this->refused(function () {
            $this->client->initializeTransaction(['name' => "\xB1\x31"]);
        });

        $this->assertSame('Invalid request', $e->getMessage());
        $this->assertTrue(FakeCurl::$requests[0][CURLOPT_POST]);
        $this->assertSame('', FakeCurl::$requests[0][CURLOPT_POSTFIELDS]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function dotSegmentProvider(): array
    {
        return ['current' => ['.'], 'parent' => ['..']];
    }

    /**
     * @dataProvider dotSegmentProvider
     */
    public function testDotSegmentReferenceIsRefusedBeforeAnyRequest(string $reference): void
    {
        $e = $this->refused(function () use ($reference) {
            $this->client->verifyTransaction($reference);
        });

        $this->assertSame('Invalid transaction reference', $e->getMessage());
        $this->assertSame([], FakeCurl::$requests);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function dottedReferenceProvider(): array
    {
        return ['three dots' => ['...'], 'inner dots' => ['a..b'], 'leading dot' => ['.a'], 'path' => ['../a']];
    }

    /**
     * @dataProvider dottedReferenceProvider
     */
    public function testOtherReferencesWithDotsAreStillVerified(string $reference): void
    {
        FakeCurl::respond(200, '{"status":true}');

        $this->client->verifyTransaction($reference);

        $this->assertSame(
            'https://api.paystack.co/transaction/verify/' . rawurlencode($reference),
            FakeCurl::$requests[0][CURLOPT_URL]
        );
    }

    public function testALookUpIsTheSameRequestWithAShortLimit(): void
    {
        FakeCurl::respond(200, '{"status":true,"data":{"reference":"a/b c"}}');
        FakeCurl::respond(200, '{"status":true,"data":{"reference":"a/b c"}}');

        $this->assertEquals($this->client->verifyTransaction('a/b c'), $this->client->lookUpTransaction('a/b c'));

        [$verify, $lookUp] = FakeCurl::$requests;
        $this->assertSame(30, $verify[CURLOPT_TIMEOUT]);
        $this->assertSame(5, $lookUp[CURLOPT_TIMEOUT]);
        unset($verify[CURLOPT_TIMEOUT], $lookUp[CURLOPT_TIMEOUT]);
        $this->assertSame($verify, $lookUp);
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function lookUpTimeoutProvider(): array
    {
        // curl reads 0 as no limit.
        return ['given' => [2, 2], 'none left' => [0, 1], 'negative' => [-3, 1]];
    }

    /**
     * @dataProvider lookUpTimeoutProvider
     */
    public function testALookUpTakesItsLimitAndNeverRunsUnlimited(int $given, int $sent): void
    {
        FakeCurl::respond(200, '{"status":true}');

        $this->client->lookUpTransaction('ref', $given);

        $this->assertSame($sent, FakeCurl::$requests[0][CURLOPT_TIMEOUT]);
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function bodyCodeProvider(): array
    {
        return [
            'a code' => ['{"status":false,"message":"No","code":"transaction_not_found"}', 'transaction_not_found'],
            'no code' => ['{"status":false,"message":"No"}', null],
            'code is a number' => ['{"status":false,"message":"No","code":404}', null],
            'code is an object' => ['{"status":false,"message":"No","code":{"a":1}}', null],
            'body is not an object' => ['[1]', null],
        ];
    }

    /**
     * @dataProvider bodyCodeProvider
     */
    public function testARefusalCarriesTheBodyCodeBesideTheStatus(string $body, ?string $code): void
    {
        FakeCurl::respond(400, $body);

        $e = $this->refused(function () {
            $this->client->lookUpTransaction('ref');
        });

        $this->assertSame($code, $e->getPaystackCode());
        $this->assertSame(400, $e->getCode());
    }

    public function testALookUpRefusesADotSegmentReference(): void
    {
        $this->refused(function () {
            $this->client->lookUpTransaction('..');
        });

        $this->assertSame([], FakeCurl::$requests);
    }

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function refusedKeyStatusProvider(): array
    {
        return [
            'no answer' => [0, false],
            'ok with a false flag' => [200, false],
            'bad request' => [400, false],
            'unauthorised' => [401, true],
            'forbidden' => [403, true],
            'not found' => [404, false],
            'rate limited' => [429, false],
            'server error' => [500, false],
        ];
    }

    /**
     * @dataProvider refusedKeyStatusProvider
     */
    public function testOnlyUnauthorisedAndForbiddenMeanARefusedKey(int $status, bool $isRefused): void
    {
        $this->assertSame($isRefused, (new ApiException('refused', $status))->isKeyRefused());
    }

    /**
     * @return array<string, array{0: string, 1: array, 2: string}>
     */
    public static function scopedCallProvider(): array
    {
        return [
            'verify' => ['verifyTransaction', ['ref'], 'Transactions read'],
            'look-up' => ['lookUpTransaction', ['ref'], 'Transactions read'],
            'initialize' => ['initializeTransaction', [['amount' => 100]], 'Transactions write'],
        ];
    }

    /**
     * @dataProvider scopedCallProvider
     */
    public function testAScopeRefusalNamesTheMissingPermission(string $call, array $args, string $permission): void
    {
        FakeCurl::respond(403, json_encode([
            'status' => false,
            'message' => PermissionChecker::SCOPE_DENIED_MESSAGE,
            'code' => 'a_code',
        ]));

        $e = $this->refused(function () use ($call, $args) {
            $this->client->$call(...$args);
        });

        $this->assertSame(
            "Paystack refused this request: the restricted key is not allowed to make it. Give the key the "
                . "$permission permission in your Paystack Dashboard: Developers > API configuration > "
                . 'Restricted API keys.',
            $e->getMessage()
        );
        $this->assertSame(403, $e->getCode());
        $this->assertSame('a_code', $e->getPaystackCode());
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function notAScopeRefusalProvider(): array
    {
        return [
            'another 403' => [403, 'Not allowed for this business'],
            'almost the same words' => [403, PermissionChecker::SCOPE_DENIED_MESSAGE . '.'],
            'same words, other status' => [401, PermissionChecker::SCOPE_DENIED_MESSAGE],
            'same words, 200' => [200, PermissionChecker::SCOPE_DENIED_MESSAGE],
        ];
    }

    /**
     * @dataProvider notAScopeRefusalProvider
     */
    public function testAnythingElseKeepsPaystacksMessage(int $status, string $message): void
    {
        FakeCurl::respond($status, json_encode(['status' => false, 'message' => $message]));

        $e = $this->refused(function () {
            $this->client->verifyTransaction('ref');
        });

        $this->assertSame($message, $e->getMessage());
        $this->assertSame($status, $e->getCode());
    }

    public function testAScopeRefusalOutsideTransactionsNamesNoPermission(): void
    {
        FakeCurl::respond(403, json_encode([
            'status' => false,
            'message' => PermissionChecker::SCOPE_DENIED_MESSAGE,
        ]));
        // Both public calls are under /transaction, so only a later one could take this path.
        $request = new \ReflectionMethod(PaystackApiClient::class, 'request');

        $e = $this->refused(function () use ($request) {
            $request->invoke($this->client, 'GET', '/refund');
        });

        $this->assertSame(
            'Paystack refused this request: the restricted key is not allowed to make it. Give the key the '
                . 'permission this request needs in your Paystack Dashboard: Developers > API configuration > '
                . 'Restricted API keys.',
            $e->getMessage()
        );
    }
}
