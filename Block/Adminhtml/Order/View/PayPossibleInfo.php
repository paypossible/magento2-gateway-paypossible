<?php
namespace PayPossible\PaymentGateway\Block\Adminhtml\Order\View;

use Magento\Framework\View\Element\Template;

class PayPossibleInfo extends Template
{
    /**
     * Returns the PayPossible ID associated with the order
     *
     * @param \Magento\Sales\Model\Order $order The order being viewed
     */
    public function getPayPossibleId(\Magento\Sales\Model\Order $order): ?string
    {
        return $order->getPayment()->getAdditionalInformation()['paypossible_id'] ?? null;
    }
}
