<?php

/**
 * Paystack Magento2 Module using \Magento\Payment\Model\Method\AbstractMethod
 * Copyright (C) 2019 Paystack.com
 *
 * This file is part of Pstk/Paystack.
 *
 * Pstk/Paystack is free software => you can redistribute it and/or modify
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
 * along with this program. If not, see <http =>//www.gnu.org/licenses/>.
 */

namespace Pstk\Paystack\Controller\Payment;

use Magento\Sales\Model\Order;

class Recreate extends AbstractInlinePayment {

    private const KEPT_COMMENT = "Paystack: a payment for this order may still be going through, "
        . "so the order was not cancelled.";

    /**
     * @var \Magento\Quote\Api\CartRepositoryInterface
     */
    private $quoteRepository;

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
            ?\Pstk\Paystack\Gateway\Validator\TransactionValidator $transactionValidator = null,
            ?\Pstk\Paystack\Model\PaymentSettlement $paymentSettlement = null,
            ?\Pstk\Paystack\Model\WebhookOrderResolver $webhookOrderResolver = null,
            ?\Magento\Quote\Api\CartRepositoryInterface $quoteRepository = null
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
        // Defaulted for subclasses built with the arguments this class has already released.
        $this->quoteRepository = $quoteRepository ?? \Magento\Framework\App\ObjectManager::getInstance()
            ->get(\Magento\Quote\Api\CartRepositoryInterface::class);
    }

    public function execute() {

        $order = $this->checkoutSession->getLastRealOrder();

        // No last real order at all is a benign repeat hit — double-submit, back
        // button, refresh, or an expired session — not an incident. Just send the
        // customer back to checkout.
        if (!$order->getId()) {
            return $this->_redirect('checkout', ['_fragment' => 'payment']);
        }

        if (!$this->isPostedOrderId($order) || !$this->isOfCurrentWebsite($order)) {
            $this->messageManager->addNoticeMessage(__(
                'This checkout page is out of date. Please check your cart and your orders before paying again.'
            ));
            return $this->_redirect('checkout/cart');
        }

        // A GET to this route is anonymous and unauthenticated. These guards stop it
        // from cancelling a settled/advanced order (or one paid via a non-Paystack
        // method) and restoring its quote. They do not make a Paystack reference
        // single-use: that is the deferred R2.3 reference-consumption work.
        if (!$this->isRestartable($order)) {
            return $this->refuseRestart($order);
        }

        $payment = $this->lookUpPayment($order);
        if ($payment['state'] === self::PAID) {
            $reason = $this->settlePayment($payment['response'], $order, $payment['reference']);

            return $reason === null
                ? $this->redirectToFinal(true)
                : $this->redirectToFinal(false, $this->transactionValidator->customerMessage($reason));
        }
        if ($payment['state'] !== self::NONE) {
            return $this->keepOrder($order);
        }

        // The look-ups take long enough for a webhook to have settled the order, and
        // saving the copy loaded before them would undo that.
        $fresh = $this->reloadOrder($order);
        if ($fresh === null || !$this->isRestartable($fresh) || $this->transactionValidator->isPaid($fresh)) {
            return $this->refuseRestart($fresh ?? $order);
        }

        $fresh->registerCancellation("Payment failed or cancelled");
        $this->orderRepository->save($fresh);

        $this->checkoutSession->setErrorMessage('');
        $this->checkoutSession->restoreQuote();
        $this->_redirect('checkout', ['_fragment' => 'payment']);
    }

    /**
     * Allow-list, not deny-list: only the two pre-payment states are restorable,
     * so a future state this list doesn't know about fails closed. Deliberately
     * its own list, not TransactionValidator::isPayable(): this gates an
     * anonymous cancel and must not widen if "payable" ever does.
     *
     * @param Order $order
     * @return bool
     */
    private function isRestartable(Order $order): bool
    {
        return in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
            && $this->transactionValidator->isPaystackOrder($order);
    }

    private function refuseRestart(Order $order)
    {
        if ($this->transactionValidator->isPaid($order)) {
            return $this->redirectToFinal(true);
        }

        return $this->redirectToFinal(
            false,
            "We could not restart this payment. Please contact support if you "
                . "believe this is an error."
        );
    }

    /**
     * For a payment that may still be made: the order stays, and the customer gets the cart back.
     *
     * @param Order $order
     */
    private function keepOrder(Order $order)
    {
        $fresh = $this->reloadOrder($order);
        if ($fresh !== null) {
            if ($this->transactionValidator->isPaid($fresh) || !$this->isRestartable($fresh)) {
                return $this->refuseRestart($fresh);
            }
            $this->recordKept($fresh);
        }

        $this->checkoutSession->setErrorMessage('');
        $this->restoreCart($order);
        $this->messageManager->addNoticeMessage(__(
            'Your payment for order #%1 may still be going through, so we have kept that order. If you '
                . 'approved or sent it, please do not pay again and wait for the confirmation email. If you '
                . 'did not, you can check out again.',
            $order->getIncrementId()
        ));

        return $this->_redirect('checkout/cart');
    }

    /**
     * Core's restoreQuote() without its restore_quote event, on which other modules refund
     * store credit and gift cards that the kept order still uses.
     *
     * @param Order $order
     */
    private function restoreCart(Order $order): void
    {
        try {
            $quote = $this->quoteRepository->get($order->getQuoteId());
            $quote->setIsActive(1)->setReservedOrderId(null);
            $this->quoteRepository->save($quote);
            $this->checkoutSession->replaceQuote($quote);
            $this->checkoutSession->unsLastRealOrderId();
        } catch (\Throwable $e) {
            $this->logger->error('Paystack: could not restore the cart', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function recordKept(Order $order): void
    {
        try {
            foreach ($order->getStatusHistories() ?? [] as $history) {
                if (strpos((string) $history->getComment(), self::KEPT_COMMENT) !== false) {
                    return;
                }
            }
            $order->addStatusToHistory($order->getStatus(), self::KEPT_COMMENT);
            $this->orderRepository->save($order);
        } catch (\Throwable $e) {
            $this->logger->error('Paystack: could not record that the order was kept', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

}
