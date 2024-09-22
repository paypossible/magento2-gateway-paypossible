<?php
namespace PayPossible\PaymentGateway\Block\Adminhtml\Order\View;

use Magento\Framework\View\Element\Template;

class PayPossibleInfo extends Template
{
    public function getPayPossibleId($order)
    {
        return $order->getPayment()->getAdditionalInformation('paypossible_id');
    }
}

