<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Plugin;

use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\OrderRepository;
use PayPossible\PaymentGateway\Model\OrderExtensionFactory;

class OrderRepositoryPlugin
{
    /**
     * Order Comment field name
     */
    public const FIELD_NAME = 'paypossible_order_id';

    /**
     * Order Extension Factory
     *
     * @var OrderExtensionFactory
     */
    protected $extensionFactory;

    /**
     * OrderRepositoryPlugin constructor
     *
     * @param OrderExtensionFactory $extensionFactory
     */
    public function __construct(
        OrderExtensionFactory $extensionFactory
    ) {
        $this->extensionFactory = $extensionFactory;
    }

    /**
     * After get function for OrderRepository
     *
     * @param OrderRepositoryInterface $subject
     * @param OrderInterface $order
     * @return void
     */

    public function afterGet(OrderRepository $subject, OrderInterface $order)
    {
        // Get extension attributes
        $orderExtensionAttributes = $order->getExtensionAttributes();
        
        // If extension attributes are not set, create a new instance
        if (!$orderExtensionAttributes) {
            $orderExtensionAttributes = $this->orderExtensionFactory->create();
            $paypossibleOrderId = $orderExtensionAttributes->getData(self::FIELD_NAME);
            $orderExtensionAttributes->setPaypossibleOrderId($paypossibleOrderId);
        }
        
        // Set the extension attributes back to the order
        $order->setExtensionAttributes($orderExtensionAttributes);

        return $order;
    }
}
