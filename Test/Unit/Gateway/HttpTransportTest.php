<?php

namespace Pstk\Paystack\Test\Unit\Gateway;

use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Gateway\HttpTransport;
use Pstk\Paystack\Test\Unit\Fixture\FakeCurl;
use Pstk\Paystack\Test\Unit\Fixture\RestrictedKeys;

require_once __DIR__ . '/../Fixture/FakeCurl.php';

class HttpTransportTest extends TestCase
{
    protected function setUp(): void
    {
        FakeCurl::reset();
    }

    public function testRequestGoesToPaystackWithoutRedirectsAndWithTlsVerification(): void
    {
        $key = RestrictedKeys::restricted();
        FakeCurl::respond(200, '{"status":true}');

        $result = (new HttpTransport())->send('GET', '/transaction?perPage=1', $key, null, 4);

        $this->assertSame(['status' => 200, 'body' => '{"status":true}', 'error' => null, 'errno' => 0], $result);
        $options = FakeCurl::$requests[0];
        // Pinned whole, so no option that older libcurl lacks can slip in.
        $this->assertEqualsCanonicalizing(
            [
                CURLOPT_URL,
                CURLOPT_RETURNTRANSFER,
                CURLOPT_HTTPHEADER,
                CURLOPT_TIMEOUT,
                CURLOPT_FOLLOWLOCATION,
                CURLOPT_SSL_VERIFYPEER,
                CURLOPT_SSL_VERIFYHOST,
            ],
            array_keys($options)
        );
        $this->assertSame('https://api.paystack.co/transaction?perPage=1', $options[CURLOPT_URL]);
        $this->assertSame(
            ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
            $options[CURLOPT_HTTPHEADER]
        );
        $this->assertSame(4, $options[CURLOPT_TIMEOUT]);
        $this->assertTrue($options[CURLOPT_RETURNTRANSFER]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
    }

    public function testNothingFromOneRequestReachesTheNext(): void
    {
        $first = RestrictedKeys::restricted();
        $second = RestrictedKeys::restricted('live');
        FakeCurl::respond(200, '{}');
        FakeCurl::respond(200, '{}');
        $transport = new HttpTransport();

        $transport->send('POST', '/transaction/initialize', $first, '{"email":"a@b.co"}', 30);
        $transport->send('GET', '/transaction/verify/ref', $second, null, 4);

        $this->assertSame(1, FakeCurl::$handles);
        $options = FakeCurl::$requests[1];
        $this->assertArrayNotHasKey(CURLOPT_POST, $options);
        $this->assertArrayNotHasKey(CURLOPT_POSTFIELDS, $options);
        $this->assertSame(
            ['Authorization: Bearer ' . $second, 'Content-Type: application/json'],
            $options[CURLOPT_HTTPHEADER]
        );
        $this->assertSame(4, $options[CURLOPT_TIMEOUT]);
    }

    public function testPostSendsTheBodyAsGiven(): void
    {
        FakeCurl::respond(404, '{}');

        (new HttpTransport())->send('POST', '/transaction/check_authorization', 'k', '{}', 4);

        $this->assertTrue(FakeCurl::$requests[0][CURLOPT_POST]);
        $this->assertSame('{}', FakeCurl::$requests[0][CURLOPT_POSTFIELDS]);
    }

    public function testFailureReportsNoStatus(): void
    {
        FakeCurl::fail('Operation timed out', 403);

        $result = (new HttpTransport())->send('GET', '/bulkcharge', 'k', null, 4);

        $this->assertSame(['status' => 0, 'body' => '', 'error' => 'Operation timed out', 'errno' => 28], $result);
    }

    public function testHandleStillWorksAfterAFailure(): void
    {
        FakeCurl::fail('Could not resolve host', 0, 6);
        FakeCurl::respond(200, '{}');
        $transport = new HttpTransport();

        $transport->send('GET', '/bulkcharge', 'k', null, 4);
        $result = $transport->send('GET', '/bulkcharge', 'k', null, 4);

        $this->assertSame(['status' => 200, 'body' => '{}', 'error' => null, 'errno' => 0], $result);
        $this->assertSame(1, FakeCurl::$handles);
    }

    public function testPostWithoutABodyIsStillAPost(): void
    {
        FakeCurl::respond(200, '{}');

        (new HttpTransport())->send('POST', '/transaction/initialize', 'k', null, 4);

        $this->assertTrue(FakeCurl::$requests[0][CURLOPT_POST]);
        $this->assertSame('', FakeCurl::$requests[0][CURLOPT_POSTFIELDS]);
    }

    public function testOnlyAPostAsksForAFreshConnection(): void
    {
        FakeCurl::respond(200, '{}');
        FakeCurl::respond(200, '{}');
        $transport = new HttpTransport();

        $transport->send('POST', '/transaction/initialize', 'k', '{}', 4);
        $transport->send('GET', '/transaction/verify/ref', 'k', null, 4);

        $this->assertTrue(FakeCurl::$requests[0][CURLOPT_FRESH_CONNECT]);
        $this->assertArrayNotHasKey(CURLOPT_FRESH_CONNECT, FakeCurl::$requests[1]);
    }

    public function testHandleIsResetAfterASuccess(): void
    {
        FakeCurl::respond(200, '{"data":1}');

        (new HttpTransport())->send('POST', '/transaction/initialize', RestrictedKeys::restricted(), '{}', 4);

        $this->assertSame([['options' => [], 'response' => null]], FakeCurl::held());
    }

    public function testHandleIsResetAfterAFailure(): void
    {
        FakeCurl::fail('Operation timed out');

        (new HttpTransport())->send('GET', '/bulkcharge', RestrictedKeys::restricted(), null, 4);

        $this->assertSame([['options' => [], 'response' => null]], FakeCurl::held());
    }

    public function testHandleIsResetWhenCurlThrows(): void
    {
        // Nothing is scripted, so the fake curl_exec throws.
        try {
            (new HttpTransport())->send('POST', '/transaction/initialize', RestrictedKeys::restricted(), '{}', 4);
            $this->fail('Expected curl to throw.');
        } catch (\LogicException $e) {
            $this->assertSame('Unscripted curl request', $e->getMessage());
        }

        $this->assertSame([['options' => [], 'response' => null]], FakeCurl::held());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function refusedRequestProvider(): array
    {
        $control = 'The API path must not contain control characters.';
        $method = 'The request method must be GET or POST.';
        $dots = 'The API path must not contain dot segments.';
        $slash = 'The API path must start with a slash.';

        return [
            'userinfo' => ['GET', '@example.test/transaction', $slash],
            'host suffix' => ['GET', '.example.test/transaction', $slash],
            'no slash' => ['GET', 'transaction', $slash],
            'empty path' => ['GET', '', $slash],
            'parent at the end' => ['GET', '/transaction/verify/..', $dots],
            'current at the end' => ['GET', '/transaction/verify/.', $dots],
            'parent in the middle' => ['GET', '/transaction/../refund', $dots],
            'current first' => ['GET', '/./transaction', $dots],
            'parent before a query' => ['GET', '/transaction/verify/..?perPage=1', $dots],
            'parent before a fragment' => ['GET', '/transaction/verify/..#x', $dots],
            'encoded parent' => ['GET', '/transaction/verify/%2e%2E', $dots],
            'half encoded parent' => ['POST', '/transaction/.%2e/refund', $dots],
            'encoded current' => ['GET', '/transaction/verify/%2E', $dots],
            'NUL' => ['GET', "/transaction\0", $control],
            'line feed' => ['GET', "/transaction\nHost: example.test", $control],
            'carriage return' => ['POST', "/transaction\r", $control],
            'tab' => ['GET', "/transaction\t", $control],
            'unit separator' => ['GET', "/transaction\x1f", $control],
            'delete' => ['GET', "/transaction\x7f", $control],
            'PUT' => ['PUT', '/transaction', $method],
            'DELETE' => ['DELETE', '/transaction', $method],
            'lower case' => ['get', '/transaction', $method],
            'empty method' => ['', '/transaction', $method],
        ];
    }

    /**
     * @dataProvider refusedRequestProvider
     */
    public function testUnsafeRequestIsRefusedBeforeAnyCurlCall(string $method, string $path, string $message): void
    {
        try {
            (new HttpTransport())->send($method, $path, RestrictedKeys::restricted(), null, 4);
            $this->fail('Expected the request to be refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertSame([], FakeCurl::$requests);
        $this->assertSame(0, FakeCurl::$handles);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function dottedPathProvider(): array
    {
        return [
            'three dots' => ['/transaction/verify/...'],
            'inner dots' => ['/transaction/verify/a..b'],
            'leading dot' => ['/transaction/verify/.a'],
            'trailing dots' => ['/transaction/verify/a..'],
            'encoded slash after dots' => ['/transaction/verify/..%2Fa'],
            'doubly encoded dots' => ['/transaction/verify/%252e%252e'],
            'dots as a query value' => ['/transaction?from=..'],
            'dot segments in the query' => ['/transaction?next=/../a'],
        ];
    }

    /**
     * @dataProvider dottedPathProvider
     */
    public function testPathWithDotsButNoDotSegmentIsSent(string $path): void
    {
        FakeCurl::respond(200, '{}');

        (new HttpTransport())->send('GET', $path, 'k', null, 4);

        $this->assertSame('https://api.paystack.co' . $path, FakeCurl::$requests[0][CURLOPT_URL]);
    }
}
