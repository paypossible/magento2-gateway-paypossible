<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Put the PayPossible order id on the Magento order before it is saved (sales_model_service_quote_submit_before).
 *
 * CallbackProcessor sets the id on the quote before submitting it. Copying it here makes it part of the order's own
 * insert, so sales_order's unique key refuses a second Magento order for the same PayPossible order (#12), instead of
 * a second order being created and then failing to take the id.
 */
class SetPayPossibleOrderIdOnOrder implements ObserverInterface
{
    private const FIELD = 'paypossible_order_id';

    /**
     * Copy the quote's PayPossible order id, if it has one, onto the order.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $event = $observer->getEvent();
        $quote = $event->getData('quote');
        $order = $event->getData('order');
        if (!$quote instanceof DataObject || !$order instanceof DataObject) {
            return;
        }
        $payPossibleOrderId = (string) $quote->getData(self::FIELD);
        if ($payPossibleOrderId !== '') {
            $order->setData(self::FIELD, $payPossibleOrderId);
        }
    }
}
