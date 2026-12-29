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

use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use PayPossible\PaymentGateway\Model\PaymentMethod;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

/**
 * Runs Magento's real Invoice::register() with the capture case ProcessShipmentAfter requests.
 *
 * The money moves when PayPossible processes the ship call, so the observer records the invoice as captured
 * offline. These tests pin down that this pays the invoice on every supported Magento version, today and if the
 * method becomes a gateway (for example under the Payment Gateway framework).
 */
class ShipmentInvoiceCaptureTest extends TestCase
{
    use TestDoubleTrait;

    public function testOfflineCapturePaysTheInvoice(): void
    {
        $method = $this->newObject(PaymentMethod::class);
        [$invoice, $order] = $this->createInvoice($method);

        $invoice->setRequestedCaptureCase(Invoice::CAPTURE_OFFLINE);
        $invoice->register();

        $this->assertSame(Invoice::STATE_PAID, (int) $invoice->getState());
        $this->assertEquals(95.79, $order->getTotalPaid());
    }

    public function testMethodCannotCaptureOnlineSoMagentoNeverCallsItsCapture(): void
    {
        // Invoice::register() only calls capture() when this is true; a PayPossible invoice is never captured
        // online, which is why "The capture action is not available." can't be reached from shipment invoicing.
        [$invoice] = $this->createInvoice($this->newObject(PaymentMethod::class));

        $this->assertFalse($invoice->canCapture());
    }

    public function testOfflineCaptureStillPaysIfTheMethodBecomesAGateway(): void
    {
        $gatewayMethod = $this->partialStub(PaymentMethod::class, ['isGateway']);
        $gatewayMethod->method('isGateway')->willReturn(true);
        [$invoice] = $this->createInvoice($gatewayMethod);

        $invoice->setRequestedCaptureCase(Invoice::CAPTURE_OFFLINE);
        $invoice->register();

        $this->assertSame(Invoice::STATE_PAID, (int) $invoice->getState());
    }

    /**
     * Build a real, unsaved invoice for a 95.79 order paid with $method. No items, no database.
     *
     * @param PaymentMethod $method
     * @return array [Invoice, Order]
     */
    private function createInvoice(PaymentMethod $method): array
    {
        $payment = $this->newObject(Payment::class, $this->modelArguments());
        $payment->setData(['method' => PaymentMethod::METHOD_CODE, 'method_instance' => $method]);

        $invoice = $this->newObject(Invoice::class, $this->modelArguments());
        $invoice->setData(['items' => [], 'grand_total' => 95.79, 'base_grand_total' => 95.79]);

        // Only the invoice collection needs replacing; it would otherwise be loaded from the database.
        $order = $this->partialStub(Order::class, ['getInvoiceCollection']);
        $order->method('getInvoiceCollection')->willReturn(new class ([$invoice]) implements \IteratorAggregate {
            /**
             * @var array
             */
            private $items;

            /**
             * @param array $items
             */
            public function __construct(array $items)
            {
                $this->items = $items;
            }

            /**
             * @return array
             */
            public function getItems(): array
            {
                return $this->items;
            }

            /**
             * @return \Iterator
             */
            public function getIterator(): \Iterator
            {
                return new \ArrayIterator($this->items);
            }
        });
        $order->setData(['payment' => $payment, 'grand_total' => 95.79, 'base_grand_total' => 95.79]);
        $payment->setOrder($order);
        $invoice->setOrder($order);

        return [$invoice, $order];
    }
    /**
     * Constructor arguments a Magento model needs to be built without a database.
     *
     * - context: a real one, so the model gets a working event manager (a stubbed Context returns null for it).
     * - resource: models read their id field name from it while constructing. The declared AbstractResource
     *   type has no getIdFieldName(), so stub the concrete database resource instead.
     *
     * @return array
     */
    private function modelArguments(): array
    {
        return [
            'context' => $this->newObject(Context::class),
            'resource' => $this->createStub(AbstractDb::class),
        ];
    }
}
