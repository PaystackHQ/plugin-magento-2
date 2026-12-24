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

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Sales\Model\Order;
use Pstk\Paystack\Gateway\Exception\ApiException;

/**
 * Starts the inline (popup) payment for the order this session just placed.
 *
 * The answer's `outcome` is `ready` (open the popup), `paid`, `restart` (the browser
 * then calls Recreate, which cancels the order unless it may have been paid) or
 * `stop` (it must not).
 * The module's checkout asks once per order; repeats come only from scripts or third-party checkouts.
 */
class Initialize extends AbstractInlinePayment implements HttpPostActionInterface
{
    private const IN_PROGRESS_MESSAGE = "Your payment may still be going through, so we have kept your "
        . "order. If you approved or sent it, please do not pay again and wait for the confirmation email. "
        . "If you did not, you can place a new order.";

    private const STOP_MESSAGE = "We could not start a payment for this order. Please check your "
        . "order history or contact support before trying again.";

    /**
     * @var \Magento\Sales\Api\OrderPaymentRepositoryInterface
     */
    private $orderPaymentRepository;

    public function __construct(
            \Magento\Framework\App\Action\Context $context,
            \Magento\Framework\View\Result\PageFactory $resultPageFactory,
            \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
            \Magento\Sales\Api\Data\OrderInterface $orderInterface,
            \Magento\Checkout\Model\Session $checkoutSession,
            \Magento\Payment\Helper\Data $paymentHelper,
            \Magento\Framework\Message\ManagerInterface $messageManager,
            \Pstk\Paystack\Model\Ui\ConfigProvider $configProvider,
            \Magento\Store\Model\StoreManagerInterface $storeManager,
            \Magento\Framework\Event\Manager $eventManager,
            \Magento\Framework\App\Request\Http $request,
            \Psr\Log\LoggerInterface $logger,
            \Pstk\Paystack\Gateway\PaystackApiClient $paystackClient,
            \Pstk\Paystack\Gateway\Validator\TransactionValidator $transactionValidator,
            \Pstk\Paystack\Model\PaymentSettlement $paymentSettlement,
            \Pstk\Paystack\Model\WebhookOrderResolver $webhookOrderResolver,
            \Magento\Sales\Api\OrderPaymentRepositoryInterface $orderPaymentRepository
    ) {
        parent::__construct(
            $context,
            $resultPageFactory,
            $orderRepository,
            $orderInterface,
            $checkoutSession,
            $paymentHelper,
            $messageManager,
            $configProvider,
            $storeManager,
            $eventManager,
            $request,
            $logger,
            $paystackClient,
            $transactionValidator,
            $paymentSettlement,
            $webhookOrderResolver
        );
        $this->orderPaymentRepository = $orderPaymentRepository;
    }

    public function execute()
    {
        $order = null;
        // Until every check has passed, a failure must not lead the browser to cancel anything.
        $isStartable = false;

        try {
            $order = $this->checkoutSession->getLastRealOrder();
            $answer = $this->refuse($order);
            if ($answer === null) {
                $isStartable = true;
                $answer = $this->start($order);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Paystack initialize failed', [
                'order' => $isStartable ? $order->getIncrementId() : null,
                'error' => $e->getMessage(),
            ]);
            $answer = $isStartable ? $this->restart() : $this->stop();
        }

        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setData($answer);

        return $result;
    }

    /**
     * @param Order $order
     * @return array|null The answer when no transaction may be started, null when one may
     */
    private function refuse(Order $order): ?array
    {
        if (!$order->getId()
            || !$this->isPostedOrderId($order)
            || !$this->isOfCurrentWebsite($order)
            || !$this->transactionValidator->isPaystackOrder($order)
        ) {
            return $this->stop();
        }

        if (!$this->transactionValidator->isPayable($order)) {
            return $this->transactionValidator->isPaid($order) ? ['outcome' => 'paid'] : $this->stop();
        }

        if (($this->getMethod()->getConfigData('integration_type') ?: 'inline') !== 'inline') {
            return $this->restart();
        }

        return null;
    }

    /**
     * @param Order $order
     * @return array
     */
    private function start(Order $order): array
    {
        // An unmarked order starts at reference 1. If its mark was lost, Paystack refuses the
        // repeated reference and Recreate asks about it.
        $payment = $this->isStarted($order)
            ? $this->lookUpPayment($order)
            : ['state' => self::NONE, 'next' => 1];
        if ($payment['state'] === self::PAID) {
            $reason = $this->settlePayment($payment['response'], $order, $payment['reference']);

            return $reason === null
                ? ['outcome' => 'paid']
                : ['outcome' => 'stop', 'message' => $this->transactionValidator->customerMessage($reason)];
        }
        if ($payment['state'] === self::IN_PROGRESS) {
            return ['outcome' => 'stop', 'message' => self::IN_PROGRESS_MESSAGE];
        }
        if ($payment['state'] === self::UNKNOWN) {
            // No popup has opened yet, so the customer can have the cart back. Recreate asks
            // Paystack again and keeps the order if there is still no answer.
            return $this->restart();
        }
        if ($payment['next'] === null) {
            return $this->stop();
        }

        $reference = $this->inlineReference($order, $payment['next']);
        $accessCode = $this->createTransaction($order, $reference);
        if ($accessCode === null) {
            return $this->restart();
        }

        // The calls above take long enough for the order to have been paid or cancelled.
        $fresh = $this->reloadOrder($order);
        if ($fresh === null) {
            return $this->stop();
        }

        $refusal = $this->refuse($fresh);
        if ($refusal !== null) {
            return $refusal;
        }

        // The access code is only given out once the order records that it may be used.
        if (!$this->markStarted($fresh)) {
            return $this->restart();
        }

        // The popup does not report a reference for every payment method, so the browser gets ours.
        return [
            'outcome' => 'ready',
            'access_code' => $accessCode,
            'reference' => $reference,
            'quote_id' => (string) $fresh->getQuoteId(),
        ];
    }

    /**
     * @param Order $order
     * @param string $reference
     * @return string|null The new transaction's access code, or null when it cannot be offered
     */
    private function createTransaction(Order $order, string $reference): ?string
    {
        $response = $this->initializeForOrder($order, [
            'email' => $order->getCustomerEmail(),
            'reference' => $reference,
            'metadata' => $this->metadata($order),
        ]);

        $accessCode = $response->data->access_code ?? null;
        if (($response->data->reference ?? null) !== $reference || !is_string($accessCode) || $accessCode === '') {
            $this->logger->error(
                'Paystack initialize: the response has no usable access code, or another reference',
                ['order' => $order->getIncrementId()]
            );
            return null;
        }

        return $this->isChargedDifferently($order, $reference) ? null : $accessCode;
    }

    /**
     * Only the payment row is saved: saving the order could overwrite what a webhook just wrote.
     *
     * @param Order $order
     * @return bool
     */
    private function markStarted(Order $order): bool
    {
        try {
            if (!$this->isStarted($order)) {
                $payment = $order->getPayment();
                $payment->setAdditionalInformation(self::STARTED_MARK, true);
                $this->orderPaymentRepository->save($payment);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Paystack initialize: could not record that the payment was started', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
            return false;
        }

        return true;
    }

    /**
     * Paystack can convert the currency on initialize, and the resulting payment would never
     * settle this order. A failed look-up lets the payment continue, as settlement checks again,
     * unless Paystack refused the key: then nothing could confirm the payment.
     *
     * @param Order $order
     * @param string $reference
     * @return bool
     * @throws ApiException When the key is refused
     */
    private function isChargedDifferently(Order $order, string $reference): bool
    {
        try {
            $response = $this->paystackClient->lookUpTransaction($reference);
        } catch (\Throwable $e) {
            if ($e instanceof ApiException && $e->isKeyRefused()) {
                throw $e;
            }
            $this->logger->warning('Paystack initialize: could not check the new transaction', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
            return false;
        }

        if (!$this->transactionValidator->chargeDiffersFromOrder($response, $order)) {
            return false;
        }

        $data = $response->data;
        $this->logger->error(
            'Paystack initialize: Paystack would charge a different currency or amount than the order. '
                . 'Check which currencies the Paystack account accepts.',
            [
                'order' => $order->getIncrementId(),
                'expected_currency' => $order->getOrderCurrencyCode(),
                'paystack_currency' => $data->currency ?? null,
                'expected_amount' => $this->transactionValidator->expectedSubunits($order),
                'paystack_amount' => $data->requested_amount ?? $data->amount ?? null,
            ]
        );

        return true;
    }

    /**
     * The custom fields the popup sent when the browser built the transaction, plus Phone.
     *
     * @param Order $order
     * @return array
     */
    private function metadata(Order $order): array
    {
        $address = $order->getBillingAddress();
        $quoteId = (string) $order->getQuoteId();

        return [
            'quoteId' => $quoteId,
            'orderId' => (string) $order->getEntityId(),
            'referrer' => $this->storeManager->getStore()->getBaseUrl(),
            'custom_fields' => [
                $this->customField('QuoteId', 'quote id', $quoteId),
                $this->customField(
                    'Address',
                    'address',
                    $this->joinFilled($address ? array_slice((array) $address->getStreet(), 0, 2) : [])
                ),
                $this->customField('Postal Code', 'postal_code', $address ? (string) $address->getPostcode() : ''),
                $this->customField(
                    'City',
                    'city',
                    $this->joinFilled($address ? [$address->getCity(), $address->getCountryId()] : [])
                ),
                $this->customField('Phone', 'phone', $address ? (string) $address->getTelephone() : ''),
                $this->customField('Plugin', 'plugin', 'magento-2'),
            ],
        ];
    }

    private function customField(string $displayName, string $variableName, string $content): array
    {
        return ['display_name' => $displayName, 'variable_name' => $variableName, 'value' => $content];
    }

    private function joinFilled(array $parts): string
    {
        return implode(', ', array_filter(array_map('strval', $parts), 'strlen'));
    }

    private function restart(): array
    {
        return ['outcome' => 'restart', 'message' => self::START_FAILED_MESSAGE];
    }

    private function stop(): array
    {
        return ['outcome' => 'stop', 'message' => self::STOP_MESSAGE];
    }
}
