<?php

namespace Pstk\Paystack\Test\Unit\Fixture;

use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\MethodInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Pstk\Paystack\Gateway\HttpTransport;
use Pstk\Paystack\Gateway\PaystackApiClient;
use Pstk\Paystack\Gateway\RestrictedKey\PermissionChecker;

/**
 * A real API client over a transport that gets a failure, and a record of every log line,
 * to show what a failure path says about the store's credentials. A mocked client never
 * holds a key, so it could not show this.
 */
trait FailsAtPaystack
{
    /** @var array Every recorded logger call as [level, message, context] */
    private $lines = [];

    /** @var string|false|null */
    private $ignoreExceptionArgs;

    /**
     * @return array<string, array{0: array}> What HttpTransport::send() returns
     */
    public static function paystackFailureProvider(): array
    {
        $answer = function (int $status, string $body): array {
            return ['status' => $status, 'body' => $body, 'error' => null, 'errno' => 0];
        };

        return [
            'scope refusal' => [$answer(403, json_encode([
                'status' => false,
                'message' => PermissionChecker::SCOPE_DENIED_MESSAGE,
            ]))],
            'another 403' => [$answer(403, '{"status":false,"message":"Not allowed for this business"}')],
            'refused key' => [$answer(401, '{"status":false,"message":"Invalid key"}')],
            'no connection' => [['status' => 0, 'body' => '', 'error' => 'Could not resolve host', 'errno' => 6]],
            'unreadable answer' => [$answer(502, '<html></html>')],
        ];
    }

    private function failingClient(array $response, bool $isCalled = true): PaystackApiClient
    {
        // Lets a logged trace show its arguments, as a server with this setting off would.
        $this->ignoreExceptionArgs = ini_set('zend.exception_ignore_args', '0');

        $method = $this->createMock(MethodInterface::class);
        $method->method('getConfigData')->willReturnCallback(function ($field) {
            return [
                'test_mode' => true,
                'test_secret_key' => RestrictedKeys::restricted(),
                'test_webhook_secret' => WebhookSigning::secret(),
            ][$field] ?? null;
        });
        $helper = $this->createMock(PaymentHelper::class);
        $helper->method('getMethodInstance')->willReturn($method);

        $transport = $this->createMock(HttpTransport::class);
        $transport->expects($isCalled ? $this->atLeastOnce() : $this->never())
            ->method('send')
            ->willReturn($response);

        return new PaystackApiClient($helper, null, $transport);
    }

    /**
     * @after
     */
    protected function restoreExceptionArgs(): void
    {
        if (is_string($this->ignoreExceptionArgs)) {
            ini_set('zend.exception_ignore_args', $this->ignoreExceptionArgs);
        }
    }

    private function recordLines(MockObject $logger): void
    {
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $level) {
            $logger->method($level)->willReturnCallback(function ($message, array $context = []) use ($level) {
                $this->lines[] = [$level, (string) $message, $context];
            });
        }
    }

    private function assertNoCredentialIn(array $lines): void
    {
        $this->assertNotSame([], $lines, 'The failure path logged nothing, so nothing was checked');

        array_walk_recursive($lines, function (&$value) {
            if ($value instanceof \Throwable) {
                $value = (string) $value;
            }
        });
        $text = print_r($lines, true);

        // Fragments, as a trace cuts long arguments short.
        $this->assertStringNotContainsString(substr(RestrictedKeys::restricted(), 8, 7), $text);
        $this->assertStringNotContainsString(substr(WebhookSigning::secret(), 6, 7), $text);
    }
}
