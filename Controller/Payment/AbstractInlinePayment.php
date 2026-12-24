<?php

/**
 * Paystack Magento2 Module using \Magento\Payment\Model\Method\AbstractMethod
 * Copyright (C) 2019 Paystack.com
 *
 * This file is part of Pstk/Paystack.
 *
 * Pstk/Paystack is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace Pstk\Paystack\Controller\Payment;

use Magento\Sales\Model\Order;
use Pstk\Paystack\Gateway\Exception\ApiException;
use Pstk\Paystack\Gateway\Validator\TransactionValidator;

/**
 * What starting and abandoning an inline (popup) payment share.
 */
abstract class AbstractInlinePayment extends AbstractPaystackStandard
{
    protected const PAID = 'paid';
    protected const IN_PROGRESS = 'in_progress';
    protected const UNKNOWN = 'unknown';
    protected const NONE = 'none';

    /** Order payment flag: an access code for one of the order's references may have been given out */
    protected const STARTED_MARK = 'paystack_inline_started';

    private const MAX_REFERENCES = 3;

    // Redis lets another request break the session lock after about 5 seconds.
    private const LOOK_UP_SECONDS = 4;

    /**
     * The n-th transaction reference of an order. It is calculated, so nothing has to be
     * stored to find a transaction again; the protect code keeps it from being guessed.
     *
     * @param Order $order
     * @param int $n
     * @return string
     * @throws ApiException
     */
    protected function inlineReference(Order $order, int $n): string
    {
        $protectCode = (string) $order->getProtectCode();
        if ($protectCode === '') {
            throw new ApiException('Cannot start a Paystack transaction: the order has no protect code.');
        }

        return preg_replace('/[^A-Za-z0-9]/', '-', (string) $order->getIncrementId()) . '-'
            . substr(hash('sha256', $order->getEntityId() . '|' . $protectCode . '|' . $n), 0, 16);
    }

    /**
     * @param Order $order
     * @return bool
     */
    protected function isStarted(Order $order): bool
    {
        $payment = $order->getPayment();

        return $payment !== null && (bool) $payment->getAdditionalInformation(self::STARTED_MARK);
    }

    /**
     * What Paystack knows about this order's transactions. References are used in order, so
     * the first one Paystack does not know ends the walk. The started mark does not decide
     * whether to ask, only whether no answer means UNKNOWN (marked) or NONE (unmarked).
     *
     * @param Order $order
     * @return array{state: string, reference: string|null, response: object|null, next: int|null}
     *     `reference` and `response` come with PAID; `next` is the first unused number, or null
     *     when all are used or an unmarked order got no answer
     */
    protected function lookUpPayment(Order $order): array
    {
        $result = ['state' => self::NONE, 'reference' => null, 'response' => null, 'next' => null];
        // No reference can be built without it, so none was ever used.
        if ((string) $order->getProtectCode() === '') {
            return ['next' => 1] + $result;
        }

        $isStarted = $this->isStarted($order);

        $spent = 0.0;
        for ($n = 1; $n <= self::MAX_REFERENCES; $n++) {
            $reference = $this->inlineReference($order, $n);
            try {
                // A call that throws ends the walk, so only answered ones need timing.
                $before = $this->now();
                $response = $this->lookUpWithin($reference, (int) floor(self::LOOK_UP_SECONDS - $spent));
                $spent += $this->now() - $before;
            } catch (\Throwable $e) {
                // A started order has used reference 1, so not knowing it points to another
                // account's or mode's key.
                if ($e instanceof ApiException && $e->getPaystackCode() === 'transaction_not_found'
                    && ($n > 1 || !$isStarted)
                ) {
                    $result['next'] = $n;
                    break;
                }

                $this->logger->warning('Paystack: could not look up a transaction', [
                    'order' => $order->getIncrementId(),
                    'reference' => $reference,
                    'error' => $e->getMessage(),
                ]);
                // Something already found to be in progress stays the stronger answer.
                if ($isStarted && $result['state'] === self::NONE) {
                    $result['state'] = self::UNKNOWN;
                }
                break;
            }

            if ($response->data->status === 'success') {
                return ['state' => self::PAID, 'reference' => $reference, 'response' => $response] + $result;
            }
            if ($this->transactionValidator->mayStillComplete($response)) {
                $result['state'] = self::IN_PROGRESS;
            }
        }

        return $result;
    }

    /**
     * @return float Seconds on a clock that never goes back
     */
    protected function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * One look-up of the walk, limited to what is left of its time.
     *
     * @param string $reference
     * @param int $seconds
     * @return object Verify response with a readable data->status
     * @throws ApiException
     */
    private function lookUpWithin(string $reference, int $seconds): object
    {
        if ($seconds < 1) {
            throw new ApiException('No time left to look up the transaction.');
        }

        $response = $this->paystackClient->lookUpTransaction($reference, $seconds);

        $status = $response->data->status ?? null;
        if (!is_string($status) || $status === '') {
            throw new ApiException('The verify response has no status.');
        }

        return $response;
    }

    /**
     * Settles a verified successful charge the way Callback does.
     *
     * @param object $verifyResponse
     * @param Order $order
     * @param string $reference
     * @return string|null Null once the payment is registered, otherwise the REASON_* it was not
     */
    protected function settlePayment(object $verifyResponse, Order $order, string $reference): ?string
    {
        try {
            $registration = $this->paymentSettlement->register(
                $verifyResponse,
                $order,
                $this->paystackClient->isOrderInTestMode($order)
            );
            $reason = $registration['reason'];
        } catch (\Throwable $e) {
            $this->logger->error('Paystack: could not register a successful payment', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
            $reason = TransactionValidator::REASON_REGISTRATION_FAILED;
        }

        if ($reason !== null) {
            $this->logger->warning('Paystack: a successful payment could not settle its order', [
                'order' => $order->getIncrementId(),
                'reference' => $reference,
                'reason' => $reason,
            ]);
            return $reason;
        }

        try {
            $this->eventManager->dispatch('paystack_payment_verify_after', [
                "paystack_order" => $registration['order'],
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Paystack: payment registered, but a later step failed', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * @param Order $order
     * @return bool
     */
    protected function isPostedOrderId(Order $order): bool
    {
        return $this->transactionValidator->isOrderIdAbsentOrMatching($this->request->getParam('order_id'), $order);
    }

    /**
     * @param Order $order
     * @return bool
     */
    protected function isOfCurrentWebsite(Order $order): bool
    {
        // getStore(null) is the current store, which would pass the comparison.
        $storeId = $order->getStoreId();

        return $storeId !== null
            && (int) $this->storeManager->getStore($storeId)->getWebsiteId()
                === (int) $this->storeManager->getStore()->getWebsiteId();
    }

    /**
     * @param Order $order
     * @return Order|null The stored order as it is now, or null when it cannot be read
     */
    protected function reloadOrder(Order $order): ?Order
    {
        try {
            $fresh = $this->orderRepository->get($order->getEntityId());
        } catch (\Throwable $e) {
            $this->logger->warning('Paystack: could not reload the order', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        return $fresh instanceof Order ? $fresh : null;
    }
}
