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
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class ProcessShipmentAfterTest extends TestCase
{
    use TestDoubleTrait;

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
     * @var callable Builds the observer from the doubles the test has chosen.
     */
    private $makeObserver;

    /**
     * @var ProcessShipmentAfter|null
     */
    private $observer;

    protected function setUp(): void
    {
        // Stubs by default. A test that sets expectations on one replaces it with a mock first, using the stub*()
        // helpers to keep the behaviour configured here.
        $this->client = $this->createStub(Client::class);
        $this->messageManager = $this->createStub(ManagerInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->invoiceSender = $this->createStub(InvoiceSender::class);
        $this->invoice = $this->stubInvoice($this->createStub(Invoice::class));
        $this->invoiceService = $this->stubInvoiceService($this->createStub(InvoiceService::class));
        $this->transactionBuilder = $this->stubTransactionBuilder($this->createStub(BuilderInterface::class));

        $transaction = $this->createStub(Transaction::class);
        $transaction->method('addObject')->willReturnSelf();

        $this->loadedOrder = $this->createLoadedOrder(self::PP_ORDER_ID);
        $orderFactory = $this->createStub(OrderFactory::class);
        $orderFactory->method('create')->willReturnCallback(fn () => $this->loadedOrder);

        $payloadBuilder = $this->createStub(OrderPayloadBuilder::class);
        $payloadBuilder->method('build')->willReturn(['items' => []]);

        $this->makeObserver = fn (): ProcessShipmentAfter => new ProcessShipmentAfter(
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

    /**
     * The observer under test, built once from the current doubles.
     *
     * @return ProcessShipmentAfter
     */
    private function observer(): ProcessShipmentAfter
    {
        return $this->observer ??= ($this->makeObserver)();
    }

    /**
     * Make the invoice belong to an order.
     *
     * @param Invoice $invoice
     * @return Invoice
     */
    private function stubInvoice(Invoice $invoice): Invoice
    {
        $invoice->method('getOrder')->willReturn($this->createStub(Order::class));
        return $invoice;
    }

    /**
     * Make prepareInvoice() return the current $invoice double.
     *
     * @param InvoiceService $invoiceService
     * @return InvoiceService
     */
    private function stubInvoiceService(InvoiceService $invoiceService): InvoiceService
    {
        $invoiceService->method('prepareInvoice')->willReturnCallback(fn () => $this->invoice);
        return $invoiceService;
    }

    /**
     * Make the transaction builder fluent and build a saveable transaction.
     *
     * @param BuilderInterface $transactionBuilder
     * @return BuilderInterface
     */
    private function stubTransactionBuilder(BuilderInterface $transactionBuilder): BuilderInterface
    {
        foreach (['setPayment', 'setOrder', 'setTransactionId', 'setAdditionalInformation', 'setFailSafe'] as $method) {
            $transactionBuilder->method($method)->willReturnSelf();
        }
        $paymentTransaction = $this->createStub(\Magento\Sales\Model\Order\Payment\Transaction::class);
        $paymentTransaction->method('save')->willReturnSelf();
        $transactionBuilder->method('build')->willReturn($paymentTransaction);
        return $transactionBuilder;
    }

    public function testShippedOrderIsInvoiced(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->invoiceSender = $this->createMock(InvoiceSender::class);
        // A partial mock with real data access: setRequestedCaptureCase() is a magic setter and can't be mocked.
        $this->invoice = $this->stubInvoice(
            $this->getMockBuilder(Invoice::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getOrder', 'register', 'save'])
                ->getMock()
        );
        $this->client->expects($this->once())->method('shipOrder')
            ->with(self::PP_ORDER_ID, ['items' => []])
            ->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'shipped']);
        $this->invoice->expects($this->once())->method('register');
        $this->invoiceSender->expects($this->once())->method('send')->with($this->invoice);
        $this->messageManager->expects($this->never())->method('addErrorMessage');

        $this->observer()->execute($this->createEvent());

        // Paid when PayPossible processes the ship call, so recorded as captured offline.
        $this->assertSame(Invoice::CAPTURE_OFFLINE, $this->invoice->getRequestedCaptureCase());
    }

    public function testShipApiFailureLeavesOrderUninvoicedAndTellsAdmin(): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->invoiceService = $this->stubInvoiceService($this->createMock(InvoiceService::class));
        $this->client->method('shipOrder')
            ->willThrowException(new ApiException('HTTP 400', 400, '{"detail":"Order is not approved."}'));
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->callback(fn ($message) => str_contains((string) $message, 'Order is not approved.')));
        $this->logger->expects($this->once())->method('error');

        $this->observer()->execute($this->createEvent());
    }

    public function testShipResponseWithoutShippedStatusLeavesOrderUninvoiced(): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->invoiceService = $this->stubInvoiceService($this->createMock(InvoiceService::class));
        $this->client->method('shipOrder')->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'approved']);
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addErrorMessage');

        $this->observer()->execute($this->createEvent());
    }

    public function testUnsafeStoredOrderIdLeavesOrderUninvoiced(): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->invoiceService = $this->stubInvoiceService($this->createMock(InvoiceService::class));
        $this->client->method('shipOrder')->willThrowException(new \InvalidArgumentException('unsafe'));
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addErrorMessage');

        $this->observer()->execute($this->createEvent());
    }

    public function testOrderWithoutPayPossibleIdIsNotSentToApi(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->invoiceService = $this->stubInvoiceService($this->createMock(InvoiceService::class));
        $this->loadedOrder = $this->createLoadedOrder(null);
        $this->client->expects($this->never())->method('shipOrder');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        $this->observer()->execute($this->createEvent());
    }

    public function testTransactionFailureIsReportedOnceInsteadOfRecursing(): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->invoice = $this->stubInvoice($this->createMock(Invoice::class));
        $this->transactionBuilder = $this->stubTransactionBuilder($this->createMock(BuilderInterface::class));
        $this->client->method('shipOrder')->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'shipped']);
        $this->transactionBuilder->expects($this->once())->method('setPayment')
            ->willThrowException(new \RuntimeException('Deadlock'));
        $this->logger->expects($this->once())->method('error');
        $this->messageManager->expects($this->once())->method('addErrorMessage');
        $this->invoice->expects($this->never())->method('register');

        $this->observer()->execute($this->createEvent());
    }

    /**
     * @return Observer
     */
    private function createEvent(): Observer
    {
        $shipmentOrder = $this->createStub(Order::class);
        $shipment = $this->createStub(Shipment::class);
        $shipment->method('getOrder')->willReturn($shipmentOrder);
        $shipment->method('getOrderId')->willReturn(7);

        $event = $this->partialStub(Event::class);
        $event->setData('shipment', $shipment);
        $observer = $this->partialStub(Observer::class);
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
        $payment = $this->createStub(Payment::class);
        $order = $this->partialStub(
            Order::class,
            ['load', 'canInvoice', 'getPayment', 'save', 'addStatusHistoryComment', 'getBaseCurrency']
        );
        $order->method('load')->willReturnSelf();
        $order->method('canInvoice')->willReturn(true);
        $order->method('getPayment')->willReturn($payment);
        $order->method('save')->willReturnSelf();
        $order->method('addStatusHistoryComment')->willReturnCallback(function () {
            // Like the real History: setters return the History entry itself, save() is stubbed.
            return $this->partialStub(Order\Status\History::class, ['save']);
        });
        // createConfiguredStub() is PHPUnit 10+; configure the stub by hand so this runs on PHPUnit 9 too.
        $currency = $this->createStub(\Magento\Directory\Model\Currency::class);
        $currency->method('formatTxt')->willReturn('$50.00');
        $order->method('getBaseCurrency')->willReturn($currency);
        $order->setData(['paypossible_order_id' => $payPossibleOrderId, 'state' => Order::STATE_PROCESSING]);

        return $order;
    }
}
