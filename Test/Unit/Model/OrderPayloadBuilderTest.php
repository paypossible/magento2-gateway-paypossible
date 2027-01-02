<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Model;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;
use PayPossible\PaymentGateway\Model\Config;
use PayPossible\PaymentGateway\Model\OrderPayloadBuilder;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class OrderPayloadBuilderTest extends TestCase
{
    use TestDoubleTrait;

    public function testBuildsTheBodySentWithShipCancelAndRefund(): void
    {
        // Only store 2, the order's store, has these settings: the merchant block must be read for the order's store.
        $config = $this->createStub(Config::class);
        $config->method('getMerchantId')->willReturnMap([[2, 'merchant-1']]);
        $config->method('getValue')->willReturnMap([
            ['merchant_name', 2, 'Acme'],
            ['merchant_address', 2, '18th street'],
            ['merchant_city', 2, 'San Francisco'],
            ['merchant_state', 2, 'CA'],
            ['merchant_postal_code', 2, '94105'],
            ['merchant_email', 2, 'merchant@example.test'],
            ['merchant_phone', 2, '5555550100'],
        ]);

        $item = $this->partialStub(Item::class);
        $item->setData(['name' => 'Chair', 'qty_ordered' => 2, 'price' => '25.00', 'sku' => 'CH-1']);

        $billing = $this->partialStub(Address::class);
        $billing->setData('email', 'shopper@example.test');

        $order = $this->partialStub(Order::class, ['getAllVisibleItems', 'getBillingAddress']);
        $order->method('getAllVisibleItems')->willReturn([$item]);
        $order->method('getBillingAddress')->willReturn($billing);
        $order->setData([
            'customer_firstname' => 'Ann',
            'customer_lastname' => 'Smith',
            'grand_total' => '50.00',
            'store_id' => 2,
        ]);

        $this->assertSame(
            [
                'user' => ['first_name' => 'Ann', 'last_name' => 'Smith', 'email' => 'shopper@example.test'],
                'merchant' => [
                    'name' => 'Acme',
                    'code' => 'merchant-1',
                    'address' => [
                        'street1' => '18th street',
                        'city' => 'San Francisco',
                        'state' => 'CA',
                        'zip' => '94105',
                    ],
                    'email' => ['email' => 'merchant@example.test'],
                    'phone' => ['number' => '5555550100', 'primary' => true],
                ],
                'lead' => ['amount' => '50.00', 'status' => 'initial'],
                // Order\Item::getPrice() returns a float.
                'items' => [['description' => 'Chair', 'quantity' => 2, 'price' => 25.0, 'sku' => 'CH-1']],
            ],
            (new OrderPayloadBuilder($config))->build($order)
        );
    }
}
