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

use Magento\Framework\DB\Transaction;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Service\InvoiceService;
use Psr\Log\LoggerInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\OrderPayloadBuilder;
use PayPossible\PaymentGateway\Observer\ProcessShipmentAfter;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ProcessShipmentAfterTest extends TestCase
{
    private const PP_ORDER_ID = '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b';

    /**
     * @var Client|MockObject
     */
    private $client;

    /**
     * @var InvoiceService|MockObject
     */
    private $invoiceService;

    /**
     * @var Invoice|MockObject
     */
    private $invoice;

    /**
     * @var InvoiceSender|MockObject
     */
    private $invoiceSender;

    /**
     * @var BuilderInterface|MockObject
     */
    private $transactionBuilder;

    /**
     * @var ManagerInterface|MockObject
     */
    private $messageManager;

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * @var Order Freshly loaded order, as the observer reads it.
     */
    private $loadedOrder;

    /**
     * @var ProcessShipmentAfter
     */
    private $observer;

    protected function setUp(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->invoiceService = $this->createMock(InvoiceService::class);
        $this->invoice = $this->createMock(Invoice::class);
        $this->invoice->method('getOrder')->willReturn($this->createMock(Order::class));
        $this->invoiceService->method('prepareInvoice')->willReturn($this->invoice);

        $transaction = $this->createMock(Transaction::class);
        $transaction->method('addObject')->willReturnSelf();

        $this->transactionBuilder = $this->createMock(BuilderInterface::class);
        foreach (['setPayment', 'setOrder', 'setTransactionId', 'setAdditionalInformation', 'setFailSafe'] as $method) {
            $this->transactionBuilder->method($method)->willReturnSelf();
        }
        $paymentTransaction = $this->createMock(\Magento\Sales\Model\Order\Payment\Transaction::class);
        $paymentTransaction->method('save')->willReturnSelf();
        $this->transactionBuilder->method('build')->willReturn($paymentTransaction);

        $this->loadedOrder = $this->createLoadedOrder(self::PP_ORDER_ID);
        $orderFactory = $this->createMock(OrderFactory::class);
        $orderFactory->method('create')->willReturnCallback(fn () => $this->loadedOrder);

        $this->invoiceSender = $this->createMock(InvoiceSender::class);
        $payloadBuilder = $this->createMock(OrderPayloadBuilder::class);
        $payloadBuilder->method('build')->willReturn(['items' => []]);

        $this->observer = new ProcessShipmentAfter(
            $this->logger,
            $this->client,
            $payloadBuilder,
            $this->invoiceService,
            $this->invoiceSender,
            $transaction,
            $this->transactionBuilder,
            $orderFactory,
            $this->messageManager
        );
    }

    public function testShippedOrderIsInvoiced(): void
    {
        $this->client->expects($this->once())->method('shipOrder')
            ->with(self::PP_ORDER_ID, ['items' => []])
            ->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'shipped']);
        $this->invoice->expects($this->once())->method('register');
        $this->invoiceSender->expects($this->once())->method('send')->with($this->invoice);
        $this->messageManager->expects($this->never())->method('addErrorMessage');

        $this->observer->execute($this->createEvent());
    }

    public function testShipApiFailureLeavesOrderUninvoicedAndTellsAdmin(): void
    {
        $this->client->method('shipOrder')
            ->willThrowException(new ApiException('HTTP 400', 400, '{"detail":"Order is not approved."}'));
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->callback(fn ($message) => str_contains((string) $message, 'Order is not approved.')));
        $this->logger->expects($this->once())->method('error');

        $this->observer->execute($this->createEvent());
    }

    public function testShipResponseWithoutShippedStatusLeavesOrderUninvoiced(): void
    {
        $this->client->method('shipOrder')->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'approved']);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addErrorMessage');

        $this->observer->execute($this->createEvent());
    }

    public function testUnsafeStoredOrderIdLeavesOrderUninvoiced(): void
    {
        $this->client->method('shipOrder')->willThrowException(new \InvalidArgumentException('unsafe'));
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addErrorMessage');

        $this->observer->execute($this->createEvent());
    }

    public function testOrderWithoutPayPossibleIdIsNotSentToApi(): void
    {
        $this->loadedOrder = $this->createLoadedOrder(null);
        $this->client->expects($this->never())->method('shipOrder');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        $this->observer->execute($this->createEvent());
    }

    public function testTransactionFailureIsReportedOnceInsteadOfRecursing(): void
    {
        $this->client->method('shipOrder')->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'shipped']);
        $this->transactionBuilder->expects($this->once())->method('setPayment')
            ->willThrowException(new \RuntimeException('Deadlock'));
        $this->logger->expects($this->once())->method('error');
        $this->messageManager->expects($this->once())->method('addErrorMessage');
        $this->invoice->expects($this->never())->method('register');

        $this->observer->execute($this->createEvent());
    }

    /**
     * @return Observer
     */
    private function createEvent(): Observer
    {
        $shipmentOrder = $this->createMock(Order::class);
        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getOrder')->willReturn($shipmentOrder);
        $shipment->method('getOrderId')->willReturn(7);

        $event = $this->getMockBuilder(Event::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $event->setData('shipment', $shipment);
        $observer = $this->getMockBuilder(Observer::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $observer->setData('event', $event);

        return $observer;
    }

    /**
     * An invoiceable order as returned by OrderFactory::create()->load().
     *
     * @param string|null $payPossibleOrderId
     * @return Order
     */
    private function createLoadedOrder(?string $payPossibleOrderId): Order
    {
        $payment = $this->createMock(Payment::class);
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load', 'canInvoice', 'getPayment', 'save', 'addStatusHistoryComment', 'getBaseCurrency'])
            ->getMock();
        $order->method('load')->willReturnSelf();
        $order->method('canInvoice')->willReturn(true);
        $order->method('getPayment')->willReturn($payment);
        $order->method('save')->willReturnSelf();
        $order->method('addStatusHistoryComment')->willReturnCallback(function () {
            // Like the real History: setters return the History entry itself, save() is stubbed.
            return $this->getMockBuilder(Order\Status\History::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['save'])
                ->getMock();
        });
        $order->method('getBaseCurrency')->willReturn(
            $this->createConfiguredMock(\Magento\Directory\Model\Currency::class, ['formatTxt' => '$50.00'])
        );
        $order->setData(['paypossible_order_id' => $payPossibleOrderId, 'state' => Order::STATE_PROCESSING]);

        return $order;
    }
}
