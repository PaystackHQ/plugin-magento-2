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

use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Store\Model\StoreManagerInterface;
use Pstk\Paystack\Gateway\PaystackApiClient;


abstract class AbstractPaystackStandard extends \Magento\Framework\App\Action\Action {

    protected const START_FAILED_MESSAGE = "We could not start your Paystack payment. Please try again "
        . "or contact support if the problem continues.";

    protected $resultPageFactory;

    /**
     *
     * @var \Magento\Sales\Api\OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     *
     * @var \Magento\Sales\Api\Data\OrderInterface
     */
    protected $orderInterface;
    protected $checkoutSession;
    protected $paymentHelper;
    protected $method;
    protected $messageManager;

    /**
     *
     * @var \Pstk\Paystack\Model\Ui\ConfigProvider
     */
    protected $configProvider;

    /**
     *
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     *
     * @var PaystackApiClient
     */
    protected $paystackClient;

    /**
     * @var \Magento\Framework\Event\Manager
     */
    protected $eventManager;

    /**
     *
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     *
     * @var \Magento\Framework\App\Request\Http
     */
    protected $request;

    /**
     *
     * @var \Pstk\Paystack\Gateway\Validator\TransactionValidator
     */
    protected $transactionValidator;

    /**
     *
     * @var \Pstk\Paystack\Model\PaymentSettlement
     */
    protected $paymentSettlement;

    /**
     *
     * @var \Pstk\Paystack\Model\WebhookOrderResolver
     */
    protected $webhookOrderResolver;

    /**
     * Constructor
     *
     * @param \Magento\Framework\App\Action\Context  $context
     * @param \Magento\Framework\View\Result\PageFactory $resultPageFactory
     */
    public function __construct(
            \Magento\Framework\App\Action\Context $context,
            \Magento\Framework\View\Result\PageFactory $resultPageFactory,
            \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
            \Magento\Sales\Api\Data\OrderInterface $orderInterface,
            \Magento\Checkout\Model\Session $checkoutSession,
            PaymentHelper $paymentHelper,
            \Magento\Framework\Message\ManagerInterface $messageManager,
            \Pstk\Paystack\Model\Ui\ConfigProvider $configProvider,
            StoreManagerInterface $storeManager,
            \Magento\Framework\Event\Manager $eventManager,
            \Magento\Framework\App\Request\Http $request,
            \Psr\Log\LoggerInterface $logger,
            PaystackApiClient $paystackClient,
            ?\Pstk\Paystack\Gateway\Validator\TransactionValidator $transactionValidator = null,
            ?\Pstk\Paystack\Model\PaymentSettlement $paymentSettlement = null,
            ?\Pstk\Paystack\Model\WebhookOrderResolver $webhookOrderResolver = null
    ) {
        $this->resultPageFactory = $resultPageFactory;
        $this->orderRepository = $orderRepository;
        $this->orderInterface = $orderInterface;
        $this->checkoutSession = $checkoutSession;
        $this->paymentHelper = $paymentHelper;
        $this->messageManager = $messageManager;
        $this->configProvider = $configProvider;
        $this->storeManager = $storeManager;
        $this->eventManager = $eventManager;
        $this->request = $request;
        $this->logger = $logger;
        $this->paystackClient = $paystackClient;
        // Defaulted, not because the settlement gate is optional — it is not, and
        // a null here would silently disable it — but because this is a public
        // abstract base in a Marketplace-distributed module. A required parameter
        // added to it fatals any third-party subclass on upgrade. Magento's own
        // convention for widening a released constructor applies: fall back to the
        // ObjectManager so the guard is always present either way.
        $this->transactionValidator = $transactionValidator
            ?: \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Pstk\Paystack\Gateway\Validator\TransactionValidator::class);
        // Same nullable+ObjectManager-fallback pattern, same BC reasoning —
        // wired in via a \Pstk\Paystack\Model\PaymentSettlement\Proxy in
        // etc/frontend/di.xml so Setup.php, which never calls it, doesn't
        // eagerly build its dependency graph. Only TransactionRepositoryInterface
        // and SearchCriteriaBuilder are actually deferred by the Proxy —
        // OrderRepositoryInterface is already an eager, direct constructor
        // dependency of this class itself, so the Proxy buys it nothing.
        $this->paymentSettlement = $paymentSettlement
            ?: \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Pstk\Paystack\Model\PaymentSettlement::class);
        // Same pattern and BC reasoning again; only Webhook.php calls it, so
        // it is Proxy-wired in etc/frontend/di.xml too.
        $this->webhookOrderResolver = $webhookOrderResolver
            ?: \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Pstk\Paystack\Model\WebhookOrderResolver::class);

        parent::__construct($context);
    }

    /**
     * @return \Magento\Payment\Model\MethodInterface
     */
    protected function getMethod()
    {
        if ($this->method === null) {
            $this->method = $this->paymentHelper->getMethodInstance(\Pstk\Paystack\Model\Payment\Paystack::CODE);
        }
        return $this->method;
    }
    
    /**
     * Amount and currency always come from the order.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param array $params
     * @return object Paystack's initialize response
     * @throws \Pstk\Paystack\Gateway\Exception\ApiException
     */
    protected function initializeForOrder(\Magento\Sales\Model\Order $order, array $params) {

        // Fail closed on a missing order currency. Paystack accepts a null currency
        // silently and substitutes the integration's own default, so an empty value
        // here would charge in the wrong currency with a success response and no
        // trace.
        $currency = $order->getOrderCurrencyCode();
        if (!$currency) {
            throw new \Pstk\Paystack\Gateway\Exception\ApiException(
                'Cannot start a Paystack transaction: the order has no currency code.'
            );
        }

        // Fail closed on a missing/malformed order grand total. A non-numeric or
        // zero total would silently send amount:0 to Paystack, which would let a
        // customer "pay" nothing with a success response and no trace.
        $grandTotal = $order->getGrandTotal();
        $amount = is_numeric($grandTotal) ? $this->transactionValidator->expectedSubunits($order) : 0;
        if ($amount <= 0) {
            throw new \Pstk\Paystack\Gateway\Exception\ApiException(
                'Cannot start a Paystack transaction: the order has no valid grand total.'
            );
        }

        return $this->paystackClient->initializeTransaction(
            array_merge($params, ['amount' => $amount, 'currency' => $currency])
        );
    }

    protected function redirectToFinal($successFul = true, $message="") {
        if($successFul){
            $this->checkoutSession->setErrorMessage('');
            if($message) $this->messageManager->addSuccessMessage(__($message));
            return $this->_redirect('checkout/onepage/success');
        }

        // Without these two core's failure page only redirects to the cart, which shows the
        // message manager's messages and not error_message.
        if (!$this->checkoutSession->getLastQuoteId() || !$this->checkoutSession->getLastOrderId()) {
            if($message) $this->messageManager->addErrorMessage(__($message));
            return $this->_redirect('checkout/cart');
        }

        // Core's failure page prints the session's error_message, not the message manager's.
        $this->checkoutSession->setErrorMessage($message ? (string) __($message) : '');
        return $this->_redirect('checkout/onepage/failure');
    }
}
