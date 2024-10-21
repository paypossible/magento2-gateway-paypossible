<?php
namespace PayPossible\PaymentGateway\Model;

use PayPossible\PaymentGateway\Api\Data\OrderExtensionInterface;

class OrderExtension implements OrderExtensionInterface
{
    private $customAttribute;

    public function getPaypossibleOrderId()
    {
        return $this->customAttribute;
    }

    public function setPaypossibleOrderId($value)
    {
        $this->customAttribute = $value;
    }
}
