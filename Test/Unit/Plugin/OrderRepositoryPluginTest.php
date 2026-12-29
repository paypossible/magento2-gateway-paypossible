<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Plugin;

use Magento\Sales\Api\Data\OrderExtensionFactory;
use Magento\Sales\Api\Data\OrderExtensionInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PayPossible\PaymentGateway\Plugin\OrderRepositoryPlugin;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class OrderRepositoryPluginTest extends TestCase
{
    use TestDoubleTrait;

    private const PP_ORDER_ID = '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b';

    /**
     * @var OrderExtensionFactory
     */
    private $extensionFactory;

    /**
     * @var OrderRepositoryPlugin
     */
    private $plugin;

    protected function setUp(): void
    {
        $this->extensionFactory = $this->createStub(OrderExtensionFactory::class);
        $this->extensionFactory->method('create')->willReturnCallback(fn () => $this->createExtension());
        $this->plugin = new OrderRepositoryPlugin($this->extensionFactory);
    }

    public function testGetExposesThePayPossibleOrderId(): void
    {
        $order = $this->createOrder(self::PP_ORDER_ID);

        $result = $this->plugin->afterGet($this->createStub(OrderRepositoryInterface::class), $order);

        $this->assertSame($order, $result);
        $this->assertSame(self::PP_ORDER_ID, $order->getExtensionAttributes()->getPaypossibleOrderId());
    }

    public function testGetLeavesTheAttributeEmptyForOrdersWithoutOne(): void
    {
        $order = $this->createOrder(null);

        $this->plugin->afterGet($this->createStub(OrderRepositoryInterface::class), $order);

        $this->assertNull($order->getExtensionAttributes()->getPaypossibleOrderId());
    }

    public function testGetCreatesExtensionAttributesWhenTheOrderHasNone(): void
    {
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getExtensionAttributes', 'setExtensionAttributes'])
            ->getMock();
        $order->setData('paypossible_order_id', self::PP_ORDER_ID);
        $order->method('getExtensionAttributes')->willReturn(null);
        $attached = null;
        $order->expects($this->once())->method('setExtensionAttributes')
            ->willReturnCallback(function (OrderExtensionInterface $extension) use ($order, &$attached) {
                $attached = $extension;
                return $order;
            });

        $this->plugin->afterGet($this->createStub(OrderRepositoryInterface::class), $order);

        $this->assertInstanceOf(OrderExtensionInterface::class, $attached);
        $this->assertSame(self::PP_ORDER_ID, $attached->getPaypossibleOrderId());
    }

    public function testGetListExposesThePayPossibleOrderIdOnEveryOrder(): void
    {
        $orders = [$this->createOrder(self::PP_ORDER_ID), $this->createOrder(null), $this->createOrder('other-id')];
        $searchResult = $this->createStub(OrderSearchResultInterface::class);
        $searchResult->method('getItems')->willReturn($orders);

        $result = $this->plugin->afterGetList($this->createStub(OrderRepositoryInterface::class), $searchResult);

        $this->assertSame($searchResult, $result);
        $this->assertSame(
            [self::PP_ORDER_ID, null, 'other-id'],
            array_map(fn (Order $order) => $order->getExtensionAttributes()->getPaypossibleOrderId(), $orders)
        );
    }

    /**
     * An order carrying $payPossibleOrderId in its data, with empty extension attributes.
     *
     * @param string|null $payPossibleOrderId
     * @return Order
     */
    private function createOrder(?string $payPossibleOrderId): Order
    {
        $extension = $this->createExtension();
        $order = $this->partialStub(Order::class, ['getExtensionAttributes']);
        $order->method('getExtensionAttributes')->willReturn($extension);
        $order->setData('paypossible_order_id', $payPossibleOrderId);

        return $order;
    }

    /**
     * Order extension attributes with the paypossible_order_id accessors.
     *
     * At runtime Magento generates OrderExtension from etc/extension_attributes.xml, including these accessors.
     * The unit-test generator creates it without any methods, so tests use this stand-in.
     *
     * @return OrderExtensionInterface
     */
    private function createExtension(): OrderExtensionInterface
    {
        return new class implements OrderExtensionInterface {
            /**
             * @var string|null
             */
            private $paypossibleOrderId;

            /**
             * @return string|null
             */
            public function getPaypossibleOrderId()
            {
                return $this->paypossibleOrderId;
            }

            /**
             * @param string|null $paypossibleOrderId
             * @return $this
             */
            public function setPaypossibleOrderId($paypossibleOrderId)
            {
                $this->paypossibleOrderId = $paypossibleOrderId;
                return $this;
            }
        };
    }
}
