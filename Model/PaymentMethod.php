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

/**
 * PayPossible financing and leasing payment method.
 */
class PaymentMethod extends \Magento\Payment\Model\Method\AbstractMethod
{

    public const METHOD_CODE = 'paypossible';

    /**
     * Payment code
     *
     * @var string
     */
    protected $_code = 'paypossible';

    /**
     * Not offered when an admin creates an order: the shopper applies with PayPossible during the storefront checkout,
     * so an admin-created order would have no application. AbstractMethod reads this property, not can_use_internal.
     *
     * @var bool
     */
    protected $_canUseInternal = false;

    /**
     * Authorizes specified amount. Nothing to do: PayPossible approved the financing before the order was placed.
     *
     * @param \Magento\Payment\Model\InfoInterface $payment
     * @param float $amount
     * @return $this
     */
    public function authorize(\Magento\Payment\Model\InfoInterface $payment, $amount)
    {
        return $this;
    }
}
