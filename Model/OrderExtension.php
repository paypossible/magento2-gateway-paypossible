<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Model;

use PayPossible\PaymentGateway\Api\Data\OrderExtensionInterface;

class OrderExtension implements OrderExtensionInterface
{
    /**
     * @var string
     */
    private $customAttribute;

    /**
     * Get Paypossible Order Id
     *
     * @return string
     */
    public function getPaypossibleOrderId()
    {
        return $this->customAttribute;
    }

    /**
     * Set Paypossible Order Id
     *
     * @param string $value
     * @return void
     */
    public function setPaypossibleOrderId($value)
    {
        $this->customAttribute = $value;
    }
}
