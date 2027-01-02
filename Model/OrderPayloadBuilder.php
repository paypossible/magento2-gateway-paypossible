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

/**
 * Builds the body sent with ship, cancel and refund order actions.
 */
class OrderPayloadBuilder
{
    /**
     * @var Config
     */
    private $config;

    /**
     * @param Config $config
     */
    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * Build the body for an order action.
     *
     * @param Order $order
     * @return array<string,mixed>
     */
    public function build(Order $order): array
    {
        // The merchant details of the order's website, which may be another merchant than the default website's.
        $storeId = Config::storeIdOf($order);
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
                "name" => $this->config->getValue('merchant_name', $storeId),
                'code' => $this->config->getMerchantId($storeId),
                'address' => [
                    'street1' => $this->config->getValue('merchant_address', $storeId),
                    'city' => $this->config->getValue('merchant_city', $storeId),
                    'state' => $this->config->getValue('merchant_state', $storeId),
                    'zip' => $this->config->getValue('merchant_postal_code', $storeId),
                ],
                "email" => [
                    "email" => $this->config->getValue('merchant_email', $storeId)
                ],
                "phone" => [
                    "number" => $this->config->getValue('merchant_phone', $storeId),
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
