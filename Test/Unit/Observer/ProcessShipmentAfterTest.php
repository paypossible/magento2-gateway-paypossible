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
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\Service\InvoiceService;
use Psr\Log\LoggerInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\OrderPayloadBuilder;
use PayPossible\PaymentGateway\Observer\ProcessShipmentAfter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class ProcessShipmentAfterTest extends TestCase
{
    use TestDoubleTrait;

    private const PP_ORDER_ID = '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b';

    /**
     * In v1, an action PayPossible allows is the URL to perform it; one it doesn't is null.
     */
    private const SHIP_URL = 'https://app-staging.paypossible.com/api/v1/orders/' . self::PP_ORDER_ID . '/ship/';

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
     * @var Order The order the repository returns, as the observer reads it.
     */
    private $loadedOrder;

    /**
     * @var bool Whether the order repository has the shipment's order.
     */
    private $orderExists = true;

    /**
     * @var OrderRepositoryInterface|MockObject
     */
    private $orderRepository;

    /**
     * @var InvoiceRepositoryInterface|MockObject
     */
    private $invoiceRepository;

    /**
     * @var OrderStatusHistoryRepositoryInterface|MockObject
     */
    private $historyRepository;

    /**
     * @var OrderPaymentRepositoryInterface|MockObject
     */
    private $paymentRepository;

    /**
     * @var TransactionRepositoryInterface|MockObject
     */
    private $transactionRepository;

    /**
     * @var array The PayPossible order the stubbed GET orders/:id/ returns.
     */
    private $payPossibleOrder = [
        'id' => self::PP_ORDER_ID,
        'status' => 'approved',
        'actions' => ['ship' => self::SHIP_URL],
    ];

    /**
     * @var \Exception|null What the stubbed GET orders/:id/ throws instead, if set.
     */
    private $lookupFailure;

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
        $this->client = $this->stubClient($this->createStub(Client::class));
        $this->messageManager = $this->createStub(ManagerInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->invoiceSender = $this->createStub(InvoiceSender::class);
        $this->invoice = $this->stubInvoice($this->createStub(Invoice::class));
        $this->invoiceService = $this->stubInvoiceService($this->createStub(InvoiceService::class));
        $this->transactionBuilder = $this->stubTransactionBuilder($this->createStub(BuilderInterface::class));

        $transaction = $this->createStub(Transaction::class);
        $transaction->method('addObject')->willReturnSelf();

        $this->loadedOrder = $this->createLoadedOrder(self::PP_ORDER_ID);
        $this->orderRepository = $this->stubOrderRepository($this->createStub(OrderRepositoryInterface::class));
        $this->invoiceRepository = $this->stubSavesItsArgument($this->createStub(InvoiceRepositoryInterface::class));
        $this->historyRepository = $this->stubSavesItsArgument(
            $this->createStub(OrderStatusHistoryRepositoryInterface::class)
        );
        $this->paymentRepository = $this->stubSavesItsArgument(
            $this->createStub(OrderPaymentRepositoryInterface::class)
        );
        $this->transactionRepository = $this->stubSavesItsArgument(
            $this->createStub(TransactionRepositoryInterface::class)
        );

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
            $this->orderRepository,
            $this->messageManager,
            $this->invoiceRepository,
            $this->historyRepository,
            $this->paymentRepository,
            $this->transactionRepository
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
     * Make get(7) return $loadedOrder, or throw when $orderExists is false; save() returns the order it's given.
     *
     * @param OrderRepositoryInterface $orderRepository
     * @return OrderRepositoryInterface
     */
    private function stubOrderRepository(OrderRepositoryInterface $orderRepository): OrderRepositoryInterface
    {
        $orderRepository->method('get')->willReturnCallback(function ($id) {
            if (!$this->orderExists || $id !== 7) {
                throw new NoSuchEntityException(__('No such order %1', $id));
            }
            return $this->loadedOrder;
        });
        $orderRepository->method('save')->willReturnArgument(0);
        return $orderRepository;
    }

    /**
     * Make a repository's save() return the entity it's given, as Magento's repositories do.
     *
     * @param object $repository
     * @return object
     */
    private function stubSavesItsArgument($repository)
    {
        $repository->method('save')->willReturnArgument(0);
        return $repository;
    }

    /**
     * Make getOrder() answer with $payPossibleOrder, or throw $lookupFailure.
     *
     * @param Client $client
     * @return Client
     */
    private function stubClient(Client $client): Client
    {
        $client->method('getOrder')->willReturnCallback(function () {
            if ($this->lookupFailure !== null) {
                throw $this->lookupFailure;
            }
            return $this->payPossibleOrder;
        });
        return $client;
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
        $transactionBuilder->method('build')
            ->willReturn($this->createStub(\Magento\Sales\Model\Order\Payment\Transaction::class));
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
        $this->client->expects($this->once())->method('getOrder')->with(self::PP_ORDER_ID)
            ->willReturn($this->payPossibleOrder);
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

    public function testInvoiceAndCaptureAreSavedThroughRepositories(): void
    {
        $this->client->method('shipOrder')->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'shipped']);
        $this->orderRepository = $this->stubOrderRepository($this->createMock(OrderRepositoryInterface::class));
        $this->invoiceRepository = $this->stubSavesItsArgument($this->createMock(InvoiceRepositoryInterface::class));
        $this->historyRepository = $this->stubSavesItsArgument(
            $this->createMock(OrderStatusHistoryRepositoryInterface::class)
        );
        $this->paymentRepository = $this->stubSavesItsArgument(
            $this->createMock(OrderPaymentRepositoryInterface::class)
        );
        $this->transactionRepository = $this->stubSavesItsArgument(
            $this->createMock(TransactionRepositoryInterface::class)
        );
        $this->invoiceRepository->expects($this->once())->method('save')->with($this->invoice);
        $this->historyRepository->expects($this->once())->method('save')->with($this->callback(
            fn ($history) => $history instanceof Order\Status\History
                && (int) $history->getIsCustomerNotified() === 1
                && $history->getStatus() === Order::STATE_COMPLETE
        ));
        $this->paymentRepository->expects($this->once())->method('save')->with($this->loadedOrder->getPayment());
        $this->orderRepository->expects($this->once())->method('save')->with($this->loadedOrder);
        $this->transactionRepository->expects($this->once())->method('save');

        $this->observer()->execute($this->createEvent());
    }

    public function testShipmentIsCheckedAndSentWithTheOrdersWebsiteCredentials(): void
    {
        $this->client = $this->createMock(Client::class);
        $shipmentOrder = $this->createStub(Order::class);
        $shipmentOrder->method('getStoreId')->willReturn('2');
        $this->client->expects($this->once())->method('getOrder')->with(self::PP_ORDER_ID, 2)
            ->willReturn($this->payPossibleOrder);
        $this->client->expects($this->once())->method('shipOrder')->with(self::PP_ORDER_ID, ['items' => []], 2)
            ->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'shipped']);

        $this->observer()->execute($this->createEvent($shipmentOrder));
    }

    public function testOrderMissingFromTheRepositoryIsNotSentToApi(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->orderExists = false;
        $this->client->expects($this->never())->method('getOrder');
        $this->client->expects($this->never())->method('shipOrder');

        $this->observer()->execute($this->createEvent());
    }

    public function testShipAllowedInTheV2ShapeIsSent(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->client->method('getOrder')
            ->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'approved', 'actions' => ['ship' => true]]);
        $this->client->expects($this->once())->method('shipOrder')
            ->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'shipped']);

        $this->observer()->execute($this->createEvent());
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

    /**
     * @return array
     */
    public static function lookupFailureProvider(): array
    {
        return [
            'server error' => [new ApiException('HTTP 500', 500, '{"detail":"Internal error."}'), 'Internal error.'],
            'unknown order' => [new ApiException('HTTP 404', 404, '{"detail":"Not found."}'), 'Not found.'],
            'transport error' => [new ApiException('GET orders/ failed: timeout', 0), 'timeout'],
            'unsafe stored id' => [new \InvalidArgumentException('Refusing unsafe PayPossible id.'), 'unsafe'],
        ];
    }

    /**
     * @dataProvider lookupFailureProvider
     */
    #[DataProvider('lookupFailureProvider')]
    public function testFailedLookupLeavesOrderUnshippedAndUninvoiced(\Exception $failure, string $reason): void
    {
        $this->client = $this->stubClient($this->createMock(Client::class));
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->invoiceService = $this->stubInvoiceService($this->createMock(InvoiceService::class));
        $this->lookupFailure = $failure;
        $this->client->expects($this->never())->method('shipOrder');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->callback(fn ($message) => str_contains((string) $message, $reason)));
        $this->logger->expects($this->once())->method('error');

        $this->observer()->execute($this->createEvent());
    }

    public function testPartialShipmentIsNotSentToPayPossibleOrInvoiced(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->invoiceService = $this->stubInvoiceService($this->createMock(InvoiceService::class));
        $shipmentOrder = $this->createMock(Order::class);
        $shipmentOrder->method('canShip')->willReturn(true);
        $this->client->expects($this->never())->method('getOrder');
        $this->client->expects($this->never())->method('shipOrder');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $shipmentOrder->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(fn ($comment) => str_contains((string) $comment, 'when the last item ships')));
        $this->messageManager->expects($this->once())->method('addNoticeMessage');
        $this->messageManager->expects($this->never())->method('addErrorMessage');

        $this->observer()->execute($this->createEvent($shipmentOrder));
    }

    /**
     * Order items after Shipment::register() has added this shipment to qty_shipped.
     *
     * @return array
     */
    public static function shippedItemsProvider(): array
    {
        return [
            'one of two units shipped' => [[['qty_ordered' => 2, 'qty_shipped' => 1]], true],
            'all units shipped' => [[['qty_ordered' => 2, 'qty_shipped' => 2]], false],
            'one of two lines shipped' => [
                [['qty_ordered' => 1, 'qty_shipped' => 1], ['qty_ordered' => 1, 'qty_shipped' => 0]],
                true,
            ],
            'physical line shipped, virtual line never ships' => [
                [['qty_ordered' => 1, 'qty_shipped' => 1], ['qty_ordered' => 1, 'qty_shipped' => 0, 'is_virtual' => 1]],
                false,
            ],
        ];
    }

    /**
     * Core's real Order::canShip() decides, on the order the shipment was registered against.
     *
     * @dataProvider shippedItemsProvider
     */
    #[DataProvider('shippedItemsProvider')]
    public function testOnlyTheShipmentThatCompletesTheOrderAsksPayPossible(array $items, bool $partial): void
    {
        $this->client = $this->createMock(Client::class);
        $this->client->expects($partial ? $this->never() : $this->once())->method('getOrder')
            ->willReturn($this->payPossibleOrder);
        $this->client->method('shipOrder')->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'shipped']);

        $orderItems = array_map(function (array $data) {
            $item = $this->partialStub(Order\Item::class);
            $item->setData($data + ['product_type' => 'simple']);
            return $item;
        }, $items);
        $shipmentOrder = $this->partialStub(Order::class, ['getAllItems', 'addCommentToStatusHistory']);
        $shipmentOrder->method('getAllItems')->willReturn($orderItems);
        $shipmentOrder->setData('state', Order::STATE_PROCESSING);

        $this->observer()->execute($this->createEvent($shipmentOrder));
    }

    /**
     * @return array
     */
    public static function alreadyShippedStatusProvider(): array
    {
        return [['shipped'], ['processing'], ['paid'], ['paid_merchant']];
    }

    /**
     * An order 1.1.0 already shipped at PayPossible on an earlier partial shipment.
     *
     * @dataProvider alreadyShippedStatusProvider
     */
    #[DataProvider('alreadyShippedStatusProvider')]
    public function testOrderAlreadyShippedAtPayPossibleIsNotShippedAgain(string $status): void
    {
        $this->client = $this->stubClient($this->createMock(Client::class));
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->invoice = $this->stubInvoice($this->createMock(Invoice::class));
        $this->payPossibleOrder = ['id' => self::PP_ORDER_ID, 'status' => $status, 'actions' => ['ship' => null]];
        $this->client->expects($this->never())->method('shipOrder');
        $this->messageManager->expects($this->once())->method('addNoticeMessage')
            ->with($this->callback(
                fn ($message) => str_contains((string) $message, 'already has this order as shipped')
            ));
        $this->messageManager->expects($this->never())->method('addErrorMessage');
        $this->invoice->expects($this->once())->method('register');

        $this->observer()->execute($this->createEvent());
    }

    public function testOrderAlreadyShippedAtPayPossibleAndInvoicedIsLeftAlone(): void
    {
        $this->client = $this->stubClient($this->createMock(Client::class));
        $this->invoiceService = $this->stubInvoiceService($this->createMock(InvoiceService::class));
        $this->payPossibleOrder = ['id' => self::PP_ORDER_ID, 'status' => 'shipped', 'actions' => ['ship' => null]];
        $this->loadedOrder = $this->createLoadedOrder(self::PP_ORDER_ID, false);
        $this->client->expects($this->never())->method('shipOrder');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        $this->observer()->execute($this->createEvent());
    }

    /**
     * @return array
     */
    public static function shipNotAllowedProvider(): array
    {
        // [PayPossible status, the actions, or null for no actions at all]
        return [
            'approved but ship not allowed' => ['approved', ['ship' => null]],
            'refunded' => ['refunded', ['ship' => null, 'refund' => null]],
            'cancelled' => ['cancelled', ['ship' => null]],
            'ship false, as v2 says it' => ['approved', ['ship' => false]],
            'no actions' => ['approved', null],
        ];
    }

    /**
     * @dataProvider shipNotAllowedProvider
     * @param string $status
     * @param array<string,mixed>|null $actions
     */
    #[DataProvider('shipNotAllowedProvider')]
    public function testShipPayPossibleDoesNotAllowIsReported(string $status, ?array $actions): void
    {
        $payPossibleOrder = ['id' => self::PP_ORDER_ID, 'status' => $status];
        if ($actions !== null) {
            $payPossibleOrder['actions'] = $actions;
        }
        $this->client = $this->stubClient($this->createMock(Client::class));
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->invoiceService = $this->stubInvoiceService($this->createMock(InvoiceService::class));
        $this->payPossibleOrder = $payPossibleOrder;
        $this->client->expects($this->never())->method('shipOrder');
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->callback(fn ($message) => str_contains((string) $message, sprintf('status "%s"', $status))));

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

    public function testCaptureThatCannotBeBuiltIsReportedAndLeavesOrderUninvoiced(): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->invoice = $this->stubInvoice($this->createMock(Invoice::class));
        $this->transactionBuilder = $this->createStub(BuilderInterface::class);
        foreach (['setPayment', 'setOrder', 'setTransactionId', 'setAdditionalInformation', 'setFailSafe'] as $method) {
            $this->transactionBuilder->method($method)->willReturnSelf();
        }
        // Not Magento's Transaction model, so Payment::addTransactionCommentsToOrder() can't take it.
        $this->transactionBuilder->method('build')
            ->willReturn($this->createStub(\Magento\Sales\Api\Data\TransactionInterface::class));
        $this->client->method('shipOrder')->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'shipped']);
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->callback(fn ($message) => str_contains((string) $message, 'could not be recorded')));
        $this->invoice->expects($this->never())->method('register');

        $this->observer()->execute($this->createEvent());
    }

    /**
     * A shipment save event. By default the shipment completes the order: canShip() is false once it's registered.
     *
     * @param Order|null $shipmentOrder The order the shipment was registered against
     * @return Observer
     */
    private function createEvent(?Order $shipmentOrder = null): Observer
    {
        $shipmentOrder ??= $this->createStub(Order::class);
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
     * An invoiceable order as returned by the order repository.
     *
     * @param string|null $payPossibleOrderId
     * @param bool $canInvoice
     * @return Order
     */
    private function createLoadedOrder(?string $payPossibleOrderId, bool $canInvoice = true): Order
    {
        $payment = $this->createStub(Payment::class);
        $order = $this->partialStub(
            Order::class,
            ['canInvoice', 'getPayment', 'addStatusHistoryComment', 'getBaseCurrency']
        );
        $order->method('canInvoice')->willReturn($canInvoice);
        $order->method('getPayment')->willReturn($payment);
        $order->method('addStatusHistoryComment')->willReturnCallback(function () {
            // A real History entry, so its setters keep what the observer sets.
            return $this->partialStub(Order\Status\History::class);
        });
        // createConfiguredStub() is PHPUnit 10+; configure the stub by hand so this runs on PHPUnit 9 too.
        $currency = $this->createStub(\Magento\Directory\Model\Currency::class);
        $currency->method('formatTxt')->willReturn('$50.00');
        $order->method('getBaseCurrency')->willReturn($currency);
        $order->setData(['paypossible_order_id' => $payPossibleOrderId, 'state' => Order::STATE_PROCESSING]);

        return $order;
    }
}
