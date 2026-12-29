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

use Magento\Framework\DataObject;
use Magento\Sales\Api\Data\OrderExtensionFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Exposes the order's PayPossible order id as the paypossible_order_id extension attribute.
 *
 * It's read-only. The id is set only by a callback verified against the PayPossible API, so it isn't copied back
 * from extension attributes on save.
 */
class OrderRepositoryPlugin
{
    /**
     * sales_order column holding the PayPossible order id.
     */
    public const FIELD_NAME = 'paypossible_order_id';

    /**
     * @var OrderExtensionFactory
     */
    private $extensionFactory;

    /**
     * @param OrderExtensionFactory $extensionFactory
     */
    public function __construct(OrderExtensionFactory $extensionFactory)
    {
        $this->extensionFactory = $extensionFactory;
    }

    /**
     * Add the PayPossible order id to an order loaded by id.
     *
     * @param OrderRepositoryInterface $subject
     * @param OrderInterface $order
     * @return OrderInterface
     */
    public function afterGet(OrderRepositoryInterface $subject, OrderInterface $order): OrderInterface
    {
        $this->addPayPossibleOrderId($order);
        return $order;
    }

    /**
     * Add the PayPossible order id to every order in a search result.
     *
     * @param OrderRepositoryInterface $subject
     * @param OrderSearchResultInterface $searchResult
     * @return OrderSearchResultInterface
     */
    public function afterGetList(
        OrderRepositoryInterface $subject,
        OrderSearchResultInterface $searchResult
    ): OrderSearchResultInterface {
        foreach ($searchResult->getItems() as $order) {
            $this->addPayPossibleOrderId($order);
        }
        return $searchResult;
    }

    /**
     * Copy the order's PayPossible order id into its extension attributes.
     *
     * @param OrderInterface $order
     * @return void
     */
    private function addPayPossibleOrderId(OrderInterface $order): void
    {
        $extensionAttributes = $order->getExtensionAttributes();
        if ($extensionAttributes === null) {
            $extensionAttributes = $this->extensionFactory->create();
            $order->setExtensionAttributes($extensionAttributes);
        }
        $extensionAttributes->setPaypossibleOrderId(
            $order instanceof DataObject ? $order->getData(self::FIELD_NAME) : null
        );
    }
}
