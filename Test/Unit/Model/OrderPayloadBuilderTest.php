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
use PayPossible\PaymentGateway\Helper\Data;
use PayPossible\PaymentGateway\Model\OrderPayloadBuilder;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class OrderPayloadBuilderTest extends TestCase
{
    use TestDoubleTrait;

    public function testBuildsTheBodySentWithShipCancelAndRefund(): void
    {
        $helper = $this->createStub(Data::class);
        $helper->method('getConfigValue')->willReturnMap([
            ['merchant_id', 'merchant-1'],
            ['merchant_name', 'Acme'],
            ['merchant_address', '18th street'],
            ['merchant_city', 'San Francisco'],
            ['merchant_state', 'CA'],
            ['merchant_postal_code', '94105'],
            ['merchant_email', 'merchant@example.test'],
            ['merchant_phone', '5555550100'],
        ]);

        $item = $this->partialStub(Item::class);
        $item->setData(['name' => 'Chair', 'qty_ordered' => 2, 'price' => '25.00', 'sku' => 'CH-1']);

        $billing = $this->partialStub(Address::class);
        $billing->setData('email', 'shopper@example.test');

        $order = $this->partialStub(Order::class, ['getAllVisibleItems', 'getBillingAddress']);
        $order->method('getAllVisibleItems')->willReturn([$item]);
        $order->method('getBillingAddress')->willReturn($billing);
        $order->setData(['customer_firstname' => 'Ann', 'customer_lastname' => 'Smith', 'grand_total' => '50.00']);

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
            (new OrderPayloadBuilder($helper))->build($order)
        );
    }
}
