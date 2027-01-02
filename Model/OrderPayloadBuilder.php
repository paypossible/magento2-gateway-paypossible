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

use Magento\Sales\Model\Order;
use PayPossible\PaymentGateway\Helper\Data;

/**
 * Builds the body sent with ship, cancel and refund order actions.
 */
class OrderPayloadBuilder
{
    /**
     * @var Data
     */
    private $helper;

    /**
     * @param Data $helper
     */
    public function __construct(Data $helper)
    {
        $this->helper = $helper;
    }

    /**
     * Build the body for an order action.
     *
     * @param Order $order
     * @return array<string,mixed>
     */
    public function build(Order $order): array
    {
        $lineItems = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $lineItems[] = [
                "description" => $item->getDescription() ?? $item->getName(),
                // Order items have qty_ordered; they have no qty field.
                "quantity" => (int) $item->getQtyOrdered(),
                "price" => $item->getPrice(),
                "sku" =>  $item->getSku()
            ];
        }

        return [
            'user' => [
                'first_name' => $order->getCustomerFirstname(),
                'last_name' => $order->getCustomerLastname(),
                'email' => $order->getBillingAddress()->getEmail()
            ],
            'merchant' => [
                "name" => $this->helper->getConfigValue('merchant_name'),
                'code' => $this->helper->getConfigValue('merchant_id'),
                'address' => [
                    'street1' => $this->helper->getConfigValue('merchant_address'),
                    'city' => $this->helper->getConfigValue('merchant_city'),
                    'state' => $this->helper->getConfigValue('merchant_state'),
                    'zip' => $this->helper->getConfigValue('merchant_postal_code'),
                ],
                "email" => [
                    "email" => $this->helper->getConfigValue('merchant_email')
                ],
                "phone" => [
                    "number" => $this->helper->getConfigValue('merchant_phone'),
                    "primary" => true,
                ]
            ],
            'lead' => [
                "amount" => $order->getGrandTotal(),
                "status" => 'initial',
            ],
            'items' => $lineItems,
        ];
    }
}
