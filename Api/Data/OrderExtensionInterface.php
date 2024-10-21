<?php
namespace PayPossible\PaymentGateway\Api\Data;

interface OrderExtensionInterface
{
    public function getPaypossibleOrderId();
    public function setPaypossibleOrderId($value);
}
