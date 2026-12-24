<?php

namespace Pstk\Paystack\Gateway\RestrictedKey;

use Pstk\Paystack\Gateway\HttpTransport;

/**
 * Finds out what a restricted key may do by calling one route per permission.
 *
 * Not final and without static methods, so that Magento can proxy it.
 */
class PermissionChecker
{
    public const OK = 'ok';
    public const INVALID_KEY = 'invalid_key';
    public const MISSING_SCOPE = 'missing_scope';
    public const SENSITIVE_SCOPE = 'sensitive_scope';
    public const UNVERIFIABLE = 'unverifiable';

    public const REASON_TRANSIENT = 'transient';
    public const REASON_BLOCKED = 'blocked';
    public const REASON_SLOW = 'slow';
    public const REASON_ERROR = 'error';
    public const REASON_UNREACHABLE = 'unreachable';

    private const REQUEST_TIMEOUT = 4;
    private const BUDGET_SECONDS = 15;
    private const CURL_TIMED_OUT = 28;

    public const SCOPE_DENIED_MESSAGE = 'This restricted key is not permitted to perform this action';
    private const WRITE_PRESENT_MESSAGE = 'Sorry, this feature is no longer available.';

    private const REQUIRED = 'required';
    private const REFUSED = 'refused';

    private const PRESENT = 'present';
    private const ABSENT = 'absent';
    private const INVALID = 'invalid';
    private const INDETERMINATE = 'indeterminate';

    // Order matters: the first probe is the baseline. Never add a route that can change anything.
    // Not probed: account, balance, banks, customers, customer_insights, payment_pages, payment_requests,
    // plans, products, terminals, verification.
    private const PROBES = [
        // An empty date range: counting or sorting a large merchant's history can take longer than the limit.
        ['transactions:read', 'Transactions read', self::REQUIRED, 'GET', '/transaction?perPage=1&from=2099-01-01'],
        ['transactions:write', 'Transactions write', self::REQUIRED, 'POST', '/transaction/check_authorization'],
        ['disputes_refunds', 'Disputes and refunds', self::REFUSED, 'GET', '/refund?perPage=1'],
        ['bulk_charges', 'Bulk charges', self::REFUSED, 'GET', '/bulkcharge?perPage=1'],
        ['direct_debit', 'Direct debit', self::REFUSED, 'GET', '/directdebit/account?perPage=1'],
        ['preauthorizations', 'Preauthorizations', self::REFUSED, 'GET', '/preauthorization?perPage=1'],
        ['settlements', 'Settlements', self::REFUSED, 'GET', '/settlement?perPage=1'],
        ['subaccounts', 'Subaccounts', self::REFUSED, 'GET', '/subaccount?perPage=1'],
        ['transfers', 'Transfers', self::REFUSED, 'GET', '/transfer/config'],
        ['virtual_accounts', 'Virtual accounts', self::REFUSED, 'GET', '/pay-with-transfer/custom-accounts/status'],
        ['webhooks', 'Webhooks', self::REFUSED, 'GET', '/integration/webhooks/events-catalog'],
        ['connect', 'Connect', self::REFUSED, 'GET', '/connect/platforms?perPage=1'],
        ['payouts', 'Payouts', self::REFUSED, 'GET', '/settlement/instant/profile'],
    ];

    /** @var HttpTransport */
    private $transport;

    /** @var array<string, array> Verdicts by the SHA-256 of the key */
    private $verdicts = [];

    public function __construct(HttpTransport $transport)
    {
        $this->transport = $transport;
    }

    /**
     * A key is probed once per request: saving a new one and the re-check after the save both ask about it.
     *
     * Never throws: a proxy drops #[\SensitiveParameter], so a trace from here could expose the key.
     *
     * @param string $key
     * @return array{code: string, missing: string[], refused: string[], reason: string|null, detail: string|null,
     *         unchecked: string|null, probes: string} missing, refused and unchecked are permission labels;
     *         detail and probes ("scope:status" pairs) are safe to log
     */
    public function check(
        #[\SensitiveParameter]
        string $key
    ): array {
        try {
            $hash = hash('sha256', $key);

            return $this->verdicts[$hash] ?? $this->verdicts[$hash] = $this->decide($this->probe($key));
        } catch (\Throwable $e) {
            // Never the message or trace, either of which can hold the key.
            $detail = sprintf('%s at %s:%d', get_class($e), basename($e->getFile()), $e->getLine());

            return [
                'code' => self::UNVERIFIABLE,
                'missing' => [],
                'refused' => [],
                'reason' => self::REASON_ERROR,
                'detail' => $detail,
                'unchecked' => null,
                'probes' => '',
            ];
        }
    }

    /**
     * @return float Seconds on a monotonic clock
     */
    protected function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * @param string $key
     * @return array<int, array{scope: string, label: string, policy: string, outcome: string, status: int|null,
     *         errno: int}> status is null when no request was sent
     */
    private function probe(
        #[\SensitiveParameter]
        string $key
    ): array {
        $deadline = $this->now() + self::BUDGET_SECONDS;
        $results = [];

        foreach (self::PROBES as [$scope, $label, $policy, $method, $path]) {
            $status = null;
            $errno = 0;
            $outcome = self::INDETERMINATE;

            if ($this->now() < $deadline) {
                $response = $this->transport->send(
                    $method,
                    $path,
                    $key,
                    $method === 'POST' ? '{}' : null,
                    self::REQUEST_TIMEOUT
                );
                $status = $response['status'];
                $errno = $response['errno'];
                $outcome = $this->classify($method, $policy, $response, !$results);
            }

            $results[] = compact('scope', 'label', 'policy', 'outcome', 'status', 'errno');

            if ($outcome === self::INVALID || $outcome === self::INDETERMINATE) {
                break;
            }
        }

        return $results;
    }

    /**
     * @param string $method
     * @param string $policy
     * @param array  $response As returned by HttpTransport::send()
     * @param bool   $first
     * @return string
     */
    private function classify(string $method, string $policy, array $response, bool $first): string
    {
        $status = $response['status'];
        $decoded = json_decode($response['body'], true);
        $message = is_array($decoded) ? ($decoded['message'] ?? null) : null;

        // 401 only means the key lookup failed, so on a later probe it says nothing about the permission.
        if ($status === 401) {
            return $first ? self::INVALID : self::INDETERMINATE;
        }

        // Any other 403 may be a different gate (IP, feature), so it proves nothing.
        if ($status === 403 && $message === self::SCOPE_DENIED_MESSAGE) {
            return self::ABSENT;
        }

        if ($method === 'POST') {
            $present = $status === 404 && $message === self::WRITE_PRESENT_MESSAGE;
        } else {
            $present = ($status >= 200 && $status < 300) || ($policy === self::REFUSED && $status === 400);
        }

        return $present ? self::PRESENT : self::INDETERMINATE;
    }

    /**
     * @param array $results As returned by probe()
     * @return array As documented on check()
     */
    private function decide(array $results): array
    {
        $missing = [];
        $refused = [];
        foreach ($results as $result) {
            if ($result['policy'] === self::REQUIRED && $result['outcome'] === self::ABSENT) {
                $missing[] = $result['label'];
            } elseif ($result['policy'] === self::REFUSED && $result['outcome'] === self::PRESENT) {
                $refused[] = $result['label'];
            }
        }

        // Probing stops at the first probe without a usable answer, so only the last can be one.
        $last = end($results);
        $unanswered = $last['outcome'] === self::INDETERMINATE;
        [$reason, $detail] = $unanswered ? $this->explain($last) : [null, null];

        // A proven missing or refused permission is reported even if a later probe gave no answer.
        if ($results[0]['outcome'] === self::INVALID) {
            $code = self::INVALID_KEY;
        } elseif ($missing) {
            $code = self::MISSING_SCOPE;
        } elseif ($refused) {
            $code = self::SENSITIVE_SCOPE;
        } elseif ($unanswered) {
            $code = self::UNVERIFIABLE;
        } else {
            $code = self::OK;
        }

        return [
            'code' => $code,
            'missing' => $missing,
            'refused' => $refused,
            'reason' => $code === self::UNVERIFIABLE ? $reason : null,
            'detail' => $detail,
            'unchecked' => $unanswered ? $last['label'] : null,
            'probes' => $this->statuses($results),
        ];
    }

    /**
     * @param array $result One entry of probe() that gave no usable answer
     * @return array{0: string, 1: string} Reason and detail
     */
    private function explain(array $result): array
    {
        if ($result['status'] === null) {
            return [self::REASON_SLOW, 'budget'];
        }
        if ($result['errno']) {
            $reason = $result['errno'] === self::CURL_TIMED_OUT ? self::REASON_SLOW : self::REASON_UNREACHABLE;

            return [$reason, 'curl:' . $result['errno']];
        }

        // "Blocked" leads to advice to remove the permission, which is never right for a required one.
        $blocked = $result['status'] === 403 && $result['policy'] === self::REFUSED;

        return [$blocked ? self::REASON_BLOCKED : self::REASON_TRANSIENT, 'status:' . $result['status']];
    }

    /**
     * @param array $results As returned by probe()
     * @return string "scope:status" of each request sent
     */
    private function statuses(array $results): string
    {
        $statuses = [];
        foreach ($results as $result) {
            if ($result['status'] !== null) {
                $statuses[] = $result['scope'] . ':' . $result['status'];
            }
        }

        return implode(',', $statuses);
    }
}
