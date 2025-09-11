<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */
namespace PayPossible\PaymentGateway\Api\Data;

interface OrderExtensionInterface
{

    /**
     * Get Paypossible Order Id
     */
    public function getPaypossibleOrderId();
    
    /**
     * Set Paypossible Order Id
     *
     * @param string $value
     * @return void
     */
    public function setPaypossibleOrderId($value);
}
