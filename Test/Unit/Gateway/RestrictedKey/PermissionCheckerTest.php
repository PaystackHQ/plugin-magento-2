<?php

namespace Pstk\Paystack\Test\Unit\Gateway\RestrictedKey;

use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Gateway\HttpTransport;
use Pstk\Paystack\Gateway\RestrictedKey\PermissionChecker;
use Pstk\Paystack\Test\Unit\Fixture\FakeCurl;
use Pstk\Paystack\Test\Unit\Fixture\RestrictedKeys;

require_once __DIR__ . '/../../Fixture/FakeCurl.php';

class PermissionCheckerTest extends TestCase
{
    private const DENIED = 'This restricted key is not permitted to perform this action';

    private const GONE = 'Sorry, this feature is no longer available.';

    private const READ = '/transaction?perPage=1&from=2099-01-01';

    private const WRITE = '/transaction/check_authorization';

    /** Path => label of each permission the key must not have */
    private const REFUSED = [
        '/refund?perPage=1' => 'Disputes and refunds',
        '/bulkcharge?perPage=1' => 'Bulk charges',
        '/directdebit/account?perPage=1' => 'Direct debit',
        '/preauthorization?perPage=1' => 'Preauthorizations',
        '/settlement?perPage=1' => 'Settlements',
        '/subaccount?perPage=1' => 'Subaccounts',
        '/transfer/config' => 'Transfers',
        '/pay-with-transfer/custom-accounts/status' => 'Virtual accounts',
        '/integration/webhooks/events-catalog' => 'Webhooks',
        '/connect/platforms?perPage=1' => 'Connect',
        '/settlement/instant/profile' => 'Payouts',
    ];

    /** @var array<int, array> */
    private $calls = [];

    /** @var array<string, array{0: int, 1: string, 2?: int}|\Throwable> Overrides of the well-behaved key, by path */
    private $responses = [];

    /** @var float Seconds each request takes */
    private $duration = 0.0;

    /** @var PermissionChecker */
    private $checker;

    protected function setUp(): void
    {
        $transport = $this->createMock(HttpTransport::class);
        $transport->method('send')->willReturnCallback(function ($method, $path, $key, $body, $timeout) {
            $this->calls[] = [$method, $path, $key, $body, $timeout];
            $this->checker->clock += $this->duration;

            $response = $this->responses[$path] ?? $this->wellBehaved($path);
            if ($response instanceof \Throwable) {
                throw $response;
            }
            [$status, $body] = $response;
            $errno = $response[2] ?? ($status === 0 ? 28 : 0);

            return [
                'status' => $status,
                'body' => $body,
                'error' => $status === 0 ? 'curl failed' : null,
                'errno' => $errno,
            ];
        });

        $this->checker = new class($transport) extends PermissionChecker {
            /** @var float */
            public $clock = 1000.0;

            /** @var float Seconds that pass between two looks at the clock */
            public $drift = 0.0;

            protected function now(): float
            {
                return $this->clock += $this->drift;
            }
        };
    }

    private function wellBehaved(string $path): array
    {
        if ($path === self::READ) {
            return [200, '{"status":true,"data":[]}'];
        }
        if ($path === self::WRITE) {
            return self::answer(404, self::GONE);
        }

        return self::answer(403, self::DENIED);
    }

    private static function answer(int $status, string $message): array
    {
        return [$status, json_encode(['status' => false, 'message' => $message])];
    }

    private function check(): array
    {
        return $this->checker->check(RestrictedKeys::restricted());
    }

    private function paths(): array
    {
        return array_column($this->calls, 1);
    }

    public function testProbeTableIsPinned(): void
    {
        $this->check();

        $key = RestrictedKeys::restricted();
        $expected = [['GET', self::READ, $key, null, 4], ['POST', self::WRITE, $key, '{}', 4]];
        foreach (array_keys(self::REFUSED) as $path) {
            $expected[] = ['GET', $path, $key, null, 4];
        }

        $this->assertCount(13, $this->calls);
        $this->assertSame($expected, $this->calls);
    }

    public function testKeyWithExactlyTheRequiredPermissionsIsOk(): void
    {
        $result = $this->check();

        $this->assertSame(PermissionChecker::OK, $result['code']);
        $this->assertSame([], $result['missing']);
        $this->assertSame([], $result['refused']);
        $this->assertNull($result['reason']);
        $this->assertNull($result['detail']);
        $this->assertNull($result['unchecked']);
        $this->assertSame(
            'transactions:read:200,transactions:write:404,disputes_refunds:403,bulk_charges:403,direct_debit:403,'
            . 'preauthorizations:403,settlements:403,subaccounts:403,transfers:403,virtual_accounts:403,'
            . 'webhooks:403,connect:403,payouts:403',
            $result['probes']
        );
    }

    /**
     * @return array<string, array{0: array<int, string>, 1: array<int, string>}>
     */
    public static function missingProvider(): array
    {
        return [
            'read' => [[self::READ], ['Transactions read']],
            'write' => [[self::WRITE], ['Transactions write']],
            'both' => [[self::READ, self::WRITE], ['Transactions read', 'Transactions write']],
        ];
    }

    /**
     * @dataProvider missingProvider
     */
    public function testMissingPermissionIsNamed(array $denied, array $labels): void
    {
        foreach ($denied as $path) {
            $this->responses[$path] = self::answer(403, self::DENIED);
        }

        $result = $this->check();

        $this->assertSame(PermissionChecker::MISSING_SCOPE, $result['code']);
        $this->assertSame($labels, $result['missing']);
        $this->assertSame([], $result['refused']);
        $this->assertCount(13, $this->calls);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function presentProvider(): array
    {
        $cases = [];
        foreach (self::REFUSED as $path => $label) {
            foreach ([200, 204, 400] as $status) {
                $cases[$label . ' ' . $status] = [$path, $label, $status];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider presentProvider
     */
    public function testEachUnwantedPermissionIsNamed(string $path, string $label, int $status): void
    {
        $this->responses[$path] = [$status, '{}'];

        $result = $this->check();

        $this->assertSame(PermissionChecker::SENSITIVE_SCOPE, $result['code']);
        $this->assertSame([$label], $result['refused']);
        $this->assertSame([], $result['missing']);
        $this->assertCount(13, $this->calls);
    }

    public function testMissingAndUnwantedPermissionsAreBothReported(): void
    {
        $this->responses[self::WRITE] = self::answer(403, self::DENIED);
        $this->responses['/bulkcharge?perPage=1'] = [200, '{}'];
        $this->responses['/transfer/config'] = [200, '{}'];

        $result = $this->check();

        $this->assertSame(PermissionChecker::MISSING_SCOPE, $result['code']);
        $this->assertSame(['Transactions write'], $result['missing']);
        $this->assertSame(['Bulk charges', 'Transfers'], $result['refused']);
    }

    public function testRejectedKeyStopsAtTheFirstProbe(): void
    {
        $this->responses[self::READ] = self::answer(401, 'Invalid key');

        $result = $this->check();

        $this->assertSame(PermissionChecker::INVALID_KEY, $result['code']);
        $this->assertSame([self::READ], $this->paths());
        $this->assertSame('transactions:read:401', $result['probes']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function laterProbeProvider(): array
    {
        $cases = ['write' => [self::WRITE, 'Transactions write', 2]];
        $calls = 2;
        foreach (self::REFUSED as $path => $label) {
            $cases[$label] = [$path, $label, ++$calls];
        }

        return $cases;
    }

    /**
     * @dataProvider laterProbeProvider
     */
    public function testRejectionOfALaterProbeProvesNothing(string $path, string $label, int $calls): void
    {
        $this->responses[$path] = self::answer(401, 'Invalid key');

        $result = $this->check();

        $this->assertSame(PermissionChecker::UNVERIFIABLE, $result['code']);
        $this->assertSame('transient', $result['reason']);
        $this->assertSame('status:401', $result['detail']);
        $this->assertSame($label, $result['unchecked']);
        $this->assertSame([], $result['refused']);
        $this->assertCount($calls, $this->calls);
    }

    public function testRejectionAfterADeniedReadIsNotAPermission(): void
    {
        $this->responses[self::READ] = self::answer(403, self::DENIED);
        $this->responses['/refund?perPage=1'] = self::answer(401, 'Invalid key');

        $result = $this->check();

        $this->assertSame(PermissionChecker::MISSING_SCOPE, $result['code']);
        $this->assertSame([], $result['refused']);
        $this->assertSame('status:401', $result['detail']);
        $this->assertSame('Disputes and refunds', $result['unchecked']);
        $this->assertSame([self::READ, self::WRITE, '/refund?perPage=1'], $this->paths());
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string, 3: string, 4: int}>
     */
    public static function noAnswerProvider(): array
    {
        $other = json_encode(['message' => 'Your IP address is not allowed']);
        $denied = json_encode(['message' => self::DENIED]);
        $gone = json_encode(['message' => self::GONE]);
        $almost = json_encode(['message' => self::DENIED . '.']);

        return [
            'other 403 on read' => [self::READ, 403, $other, 'transient', 1],
            'other 403 on write' => [self::WRITE, 403, $other, 'transient', 2],
            'other 403 on a later probe' => ['/subaccount?perPage=1', 403, $other, 'blocked', 8],
            'near-miss scope message' => [self::READ, 403, $almost, 'transient', 1],
            '403 without a message' => ['/bulkcharge?perPage=1', 403, '{}', 'blocked', 4],
            '403 with malformed JSON' => ['/bulkcharge?perPage=1', 403, '{"message":', 'blocked', 4],
            '403 with the message as plain text' => ['/bulkcharge?perPage=1', 403, self::DENIED, 'blocked', 4],
            'scope message on another status' => [self::READ, 500, $denied, 'transient', 1],
            '400 on read' => [self::READ, 400, '{}', 'transient', 1],
            '404 on read' => [self::READ, 404, $gone, 'transient', 1],
            '200 on write' => [self::WRITE, 200, $gone, 'transient', 2],
            '400 on write' => [self::WRITE, 400, '{}', 'transient', 2],
            'other 404 on write' => [self::WRITE, 404, '{"message":"Not found"}', 'transient', 2],
            'malformed 404 on write' => [self::WRITE, 404, '<html>', 'transient', 2],
            'redirect' => ['/connect/platforms?perPage=1', 302, '', 'transient', 12],
            '404 on a later probe' => ['/preauthorization?perPage=1', 404, $gone, 'transient', 6],
            'rate limit' => ['/bulkcharge?perPage=1', 429, '{}', 'transient', 4],
            '500' => [self::READ, 500, '', 'transient', 1],
            '503' => ['/settlement/instant/profile', 503, '', 'transient', 13],
            'timeout on read' => [self::READ, 0, '', 'slow', 1],
            'timeout later' => ['/integration/webhooks/events-catalog', 0, '', 'slow', 11],
            '300 on read' => [self::READ, 300, '{}', 'transient', 1],
            '301 on read' => [self::READ, 301, '{}', 'transient', 1],
            '300 on a later probe' => ['/bulkcharge?perPage=1', 300, '{}', 'transient', 4],
            '301 on a later probe' => ['/bulkcharge?perPage=1', 301, '{}', 'transient', 4],
        ];
    }

    /**
     * @dataProvider noAnswerProvider
     */
    public function testAnUnexpectedAnswerIsUnverifiableAndStopsProbing(
        string $path,
        int $status,
        string $body,
        string $reason,
        int $calls
    ): void {
        $this->responses[$path] = [$status, $body];

        $result = $this->check();

        $this->assertSame(PermissionChecker::UNVERIFIABLE, $result['code']);
        $this->assertSame($reason, $result['reason']);
        $this->assertSame($status === 0 ? 'curl:28' : 'status:' . $status, $result['detail']);
        $this->assertCount($calls, $this->calls);
    }

    public function testAProvenPermissionWinsOverALaterUnexpectedAnswer(): void
    {
        $this->responses['/refund?perPage=1'] = [200, '{}'];
        $this->responses['/bulkcharge?perPage=1'] = [503, ''];

        $result = $this->check();

        $this->assertSame(PermissionChecker::SENSITIVE_SCOPE, $result['code']);
        $this->assertSame(['Disputes and refunds'], $result['refused']);
        $this->assertNull($result['reason']);
        $this->assertSame('status:503', $result['detail']);
        $this->assertSame('Bulk charges', $result['unchecked']);
        $this->assertCount(4, $this->calls);
    }

    public function testTransportExceptionIsContainedWithoutTheKey(): void
    {
        $key = RestrictedKeys::restricted();
        $error = new \Error('failed with ' . $key);
        $this->responses[self::WRITE] = $error;

        $result = $this->check();

        $this->assertSame(PermissionChecker::UNVERIFIABLE, $result['code']);
        $this->assertSame(PermissionChecker::REASON_ERROR, $result['reason']);
        $this->assertSame('error', $result['reason']);
        $this->assertSame('Error at ' . basename(__FILE__) . ':' . $error->getLine(), $result['detail']);
        $this->assertNull($result['unchecked']);
        $this->assertStringNotContainsString($key, var_export($result, true));
    }

    public function testEchoedKeyNeverReachesTheResult(): void
    {
        $key = RestrictedKeys::restricted();
        $this->responses[self::READ] = self::answer(401, 'Invalid key ' . $key);

        $this->assertStringNotContainsString($key, var_export($this->check(), true));
    }

    /**
     * @return array<string, array{0: float, 1: int}>
     */
    public static function budgetProvider(): array
    {
        return [
            'deadline passed during the fourth probe' => [4.0, 4],
            'deadline reached exactly' => [5.0, 3],
            'first probe used it all' => [20.0, 1],
        ];
    }

    /**
     * @dataProvider budgetProvider
     */
    public function testNoProbeStartsOnceTheBudgetIsSpent(float $duration, int $calls): void
    {
        $this->duration = $duration;

        $result = $this->check();

        $this->assertSame(PermissionChecker::UNVERIFIABLE, $result['code']);
        $this->assertSame('slow', $result['reason']);
        $this->assertSame('budget', $result['detail']);
        $this->assertNotNull($result['unchecked']);
        $this->assertCount($calls, $this->calls);
    }

    public function testBudgetSpentBeforeAnyProbeIsNeverOk(): void
    {
        $this->checker->drift = 20.0;

        $result = $this->check();

        $this->assertSame(PermissionChecker::UNVERIFIABLE, $result['code']);
        $this->assertSame('', $result['probes']);
        $this->assertSame('budget', $result['detail']);
        $this->assertSame('Transactions read', $result['unchecked']);
        $this->assertSame([], $this->calls);
    }

    public function testAllProbesRunWithinTheBudget(): void
    {
        $this->duration = 1.2;

        $this->assertSame(PermissionChecker::OK, $this->check()['code']);
        $this->assertCount(13, $this->calls);
    }

    public function testEveryKeyGetsItsOwnBudget(): void
    {
        $this->duration = 5.0;
        $this->assertSame(PermissionChecker::UNVERIFIABLE, $this->check()['code']);

        $this->duration = 1.0;
        $this->calls = [];
        $this->checker->clock += 1.0;

        $this->assertSame(PermissionChecker::OK, $this->checker->check(RestrictedKeys::restricted('live'))['code']);
        $this->assertCount(13, $this->calls);
    }

    public function testAKeyIsProbedOnceAndItsVerdictRepeated(): void
    {
        $first = $this->check();
        $second = $this->check();

        $this->assertSame(PermissionChecker::OK, $first['code']);
        $this->assertSame($first, $second);
        $this->assertCount(13, $this->calls);

        $this->assertSame(PermissionChecker::OK, $this->checker->check(RestrictedKeys::restricted('live'))['code']);
        $this->assertCount(26, $this->calls);
        $this->assertSame(RestrictedKeys::restricted('live'), $this->calls[13][2]);
    }

    public function testAnUnverifiableVerdictIsRememberedToo(): void
    {
        $this->responses[self::READ] = self::answer(503, 'Unavailable');

        $this->assertSame($this->check(), $this->check());
        $this->assertCount(1, $this->calls);
    }

    public function testAFaultOnThisServerIsNotRemembered(): void
    {
        $this->responses[self::READ] = new \RuntimeException('transient fault');
        $this->assertSame(PermissionChecker::REASON_ERROR, $this->check()['reason']);

        unset($this->responses[self::READ]);
        $this->assertSame(PermissionChecker::OK, $this->check()['code']);
        $this->assertCount(14, $this->calls);
    }

    public function testNothingRememberedHoldsTheKey(): void
    {
        $key = RestrictedKeys::restricted();
        $this->check();

        $kept = [];
        foreach ((new \ReflectionClass(PermissionChecker::class))->getProperties() as $property) {
            // The transport is the mock here, which records its calls.
            if (!$property->isStatic() && $property->getName() !== 'transport') {
                $kept[$property->getName()] = $property->getValue($this->checker);
            }
        }

        $this->assertSame([hash('sha256', $key)], array_keys($kept['verdicts']));
        $this->assertStringNotContainsString($key, var_export($kept, true));
    }

    public function testRealClockAllowsAllProbes(): void
    {
        $transport = $this->createMock(HttpTransport::class);
        $transport->expects($this->exactly(13))->method('send')->willReturnCallback(function ($method, $path) {
            [$status, $body] = $this->wellBehaved($path);

            return ['status' => $status, 'body' => $body, 'error' => null, 'errno' => 0];
        });

        $result = (new PermissionChecker($transport))->check(RestrictedKeys::restricted());

        $this->assertSame(PermissionChecker::OK, $result['code']);
    }

    public function testEveryProbeIsSentByTheRealTransport(): void
    {
        FakeCurl::reset();
        $paths = array_merge([self::READ, self::WRITE], array_keys(self::REFUSED));
        foreach ($paths as $path) {
            FakeCurl::respond(...$this->wellBehaved($path));
        }

        $result = (new PermissionChecker(new HttpTransport()))->check(RestrictedKeys::restricted());

        $this->assertSame(PermissionChecker::OK, $result['code'], (string) $result['detail']);
        $this->assertSame(1, FakeCurl::$handles);
        $this->assertSame(
            array_map(function (string $path): string {
                return 'https://api.paystack.co' . $path;
            }, $paths),
            array_column(FakeCurl::$requests, CURLOPT_URL)
        );
        // Only the write probe is a POST: nothing of it may carry over to the reads that follow.
        foreach (FakeCurl::$requests as $index => $options) {
            $this->assertSame($index === 1, isset($options[CURLOPT_POST]), $paths[$index]);
            $this->assertSame($index === 1, isset($options[CURLOPT_POSTFIELDS]), $paths[$index]);
        }
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function curlErrorProvider(): array
    {
        return [
            'timed out' => [28, 'slow', 'curl:28'],
            'no such host' => [6, 'unreachable', 'curl:6'],
            'connection refused' => [7, 'unreachable', 'curl:7'],
            'TLS' => [60, 'unreachable', 'curl:60'],
        ];
    }

    /**
     * @dataProvider curlErrorProvider
     */
    public function testCurlErrorNumberDecidesTheReason(int $errno, string $reason, string $detail): void
    {
        $this->responses['/transfer/config'] = [0, '', $errno];

        $result = $this->check();

        $this->assertSame($reason, $result['reason']);
        $this->assertSame($detail, $result['detail']);
        $this->assertSame('Transfers', $result['unchecked']);
    }

    public function testRealClockIsMonotonicSeconds(): void
    {
        $checker = new class($this->createMock(HttpTransport::class)) extends PermissionChecker {
            public function realNow(): float
            {
                return parent::now();
            }
        };

        $before = hrtime(true) / 1e9;
        $now = $checker->realNow();
        $after = hrtime(true) / 1e9;

        $this->assertGreaterThanOrEqual($before, $now);
        $this->assertLessThanOrEqual($after, $now);
    }
}
