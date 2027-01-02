<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use PayPossible\PaymentGateway\Observer\SetPayPossibleOrderIdOnOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SetPayPossibleOrderIdOnOrderTest extends TestCase
{
    /**
     * @var array<string,mixed> What the observer set on the order.
     */
    private $orderData = [];

    /**
     * Run the observer for a quote carrying $payPossibleOrderId.
     *
     * @param mixed $payPossibleOrderId
     * @return void
     */
    private function placeQuoteWith($payPossibleOrderId): void
    {
        $quote = $this->createStub(Quote::class);
        $quote->method('getData')->willReturnMap([['paypossible_order_id', null, $payPossibleOrderId]]);

        $order = $this->createStub(Order::class);
        $order->method('setData')->willReturnCallback(function ($key, $value = null) use ($order) {
            $this->orderData[$key] = $value;
            return $order;
        });

        $event = $this->createStub(Event::class);
        $event->method('getData')->willReturnMap([['quote', null, $quote], ['order', null, $order]]);
        $observer = $this->createStub(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        (new SetPayPossibleOrderIdOnOrder())->execute($observer);
    }

    public function testTheCallbacksPayPossibleOrderIdIsSetOnTheOrderBeforeItIsSaved(): void
    {
        $this->placeQuoteWith('1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b');

        $this->assertSame(['paypossible_order_id' => '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b'], $this->orderData);
    }

    /**
     * @return array<string,array{mixed}>
     */
    public static function otherQuoteProvider(): array
    {
        return ['no PayPossible order' => [null], 'empty' => ['']];
    }

    /**
     * @dataProvider otherQuoteProvider
     * @param mixed $payPossibleOrderId
     */
    #[DataProvider('otherQuoteProvider')]
    public function testOtherOrdersAreLeftAlone($payPossibleOrderId): void
    {
        $this->placeQuoteWith($payPossibleOrderId);

        $this->assertSame([], $this->orderData);
    }
}
