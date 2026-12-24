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

class Setup extends AbstractPaystackStandard {

    private const START_FAILED_COMMENT = "Paystack: the payment could not be started. See the store's log.";

    /**
     * Execute view action
     *
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute() {
        
        $message = '';
        $order = $this->orderInterface->loadByIncrementId($this->checkoutSession->getLastRealOrder()->getIncrementId());
        if ($order && $this->getMethod()->getCode() == $order->getPayment()->getMethod()) {

            try {
                return $this->processAuthorization($order);
            } catch (\Pstk\Paystack\Gateway\Exception\ApiException $e) {
                // The exception message is built from curl_error() and Paystack's raw
                // response body (see Gateway/PaystackApiClient::request()), so it can
                // carry internal hostnames, TLS/proxy detail, or gateway-side state —
                // the same leak D5 closed on Callback.php. Detail stays in the log and,
                // unless Paystack refused the key (a fault in the store's settings, not
                // in this order), the (admin-only) order history; the customer gets a
                // fixed, safe string.
                // Context array, not string concatenation, so an embedded newline in
                // the gateway/curl text can't forge additional log lines.
                // Never the exception itself: its trace can hold the request's data.
                $this->logger->error('Paystack setup API error', ['error' => $e->getMessage()]);
                $order->addStatusToHistory(
                    $order->getStatus(),
                    $e->isKeyRefused() ? self::START_FAILED_COMMENT : $e->getMessage()
                );
                $this->orderRepository->save($order);
                $message = self::START_FAILED_MESSAGE;
            } catch (\Throwable $e) {
                // Same rationale as the ApiException branch above, for anything else
                // processAuthorization() can throw (a missing store URL, a malformed
                // Paystack response, a save failure) — D5's Callback.php fix added
                // this same bare-Throwable catch for the identical reason.
                $this->logger->error('Paystack setup failed', ['error' => $e->getMessage()]);
                $message = self::START_FAILED_MESSAGE;
            }
        }

        $this->redirectToFinal(false, $message);
    }

    protected function processAuthorization(\Magento\Sales\Model\Order $order) {

        $tranx = $this->initializeForOrder($order, [
            'first_name' => $order->getCustomerFirstname(),
            'last_name' => $order->getCustomerLastname(),
            'email' => $order->getCustomerEmail(), // unique to customers
            'reference' => $order->getIncrementId(), // unique to transactions
            'callback_url' => $this->storeManager->getStore()->getBaseUrl() . "paystack/payment/callback",
            'metadata' => array('custom_fields' => array(
                array(
                    "display_name"=>"Plugin",
                    "variable_name"=>"plugin",
                    "value"=>"magento-2"
                )
            )) 
        ]);

        //var_dump($tranx); die();

        // A customer must not be sent to pay when the key could not confirm the payment.
        try {
            $this->paystackClient->lookUpTransaction($order->getIncrementId());
        } catch (\Throwable $e) {
            if ($e instanceof \Pstk\Paystack\Gateway\Exception\ApiException && $e->isKeyRefused()) {
                throw $e;
            }
            $this->logger->warning('Paystack setup: could not check the new transaction', [
                'error' => $e->getMessage(),
            ]);
        }

        $redirectFactory = $this->resultRedirectFactory->create();
        $redirectFactory->setUrl($tranx->data->authorization_url);


        return $redirectFactory;
    }

}
