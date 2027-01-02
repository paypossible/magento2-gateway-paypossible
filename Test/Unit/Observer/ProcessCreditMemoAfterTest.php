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
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Event\Observer;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Psr\Log\LoggerInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\OrderPayloadBuilder;
use PayPossible\PaymentGateway\Observer\ProcessCreditMemoAfter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class ProcessCreditMemoAfterTest extends TestCase
{
    use TestDoubleTrait;

    private const PP_ORDER_ID = '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b';

    /**
     * @var Client|MockObject
     */
    private $client;

    /**
     * @var ManagerInterface|MockObject
     */
    private $messageManager;

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * @var string|null
     */
    private $payPossibleOrderId = self::PP_ORDER_ID;

    /**
     * @var bool Whether the order repository has the credit memo's order.
     */
    private $orderExists = true;

    /**
     * @var callable Builds the subject from the doubles the test has chosen.
     */
    private $makeObserver;

    /**
     * @var ProcessCreditMemoAfter|null
     */
    private $observer;

    protected function setUp(): void
    {
        $this->client = $this->createStub(Client::class);
        $this->messageManager = $this->createStub(ManagerInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);

        $orderRepository = $this->createStub(OrderRepositoryInterface::class);
        $orderRepository->method('get')->willReturnCallback(function ($id) {
            if (!$this->orderExists || $id !== 7) {
                throw new NoSuchEntityException(__('No such order %1', $id));
            }
            $order = $this->partialStub(Order::class);
            $order->setData('paypossible_order_id', $this->payPossibleOrderId);
            return $order;
        });

        $payloadBuilder = $this->createStub(OrderPayloadBuilder::class);
        $payloadBuilder->method('build')->willReturn(['items' => []]);

        $this->makeObserver = fn (): ProcessCreditMemoAfter => new ProcessCreditMemoAfter(
            $this->logger,
            $this->client,
            $payloadBuilder,
            $orderRepository,
            $this->messageManager
        );
    }

    /**
     * The subject under test, built once from the current doubles.
     *
     * @return ProcessCreditMemoAfter
     */
    private function observer(): ProcessCreditMemoAfter
    {
        return $this->observer ??= ($this->makeObserver)();
    }

    /**
     * @return array
     */
    public static function acceptedStatusProvider(): array
    {
        return [['refunding'], ['refunded']];
    }

    /**
     * @dataProvider acceptedStatusProvider
     */
    #[DataProvider('acceptedStatusProvider')]
    public function testAcceptedRefundReportsNoError(string $status): void
    {
        $this->client = $this->createMock(Client::class);
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->client->expects($this->once())->method('refundOrder')
            ->with(self::PP_ORDER_ID, ['items' => []])
            ->willReturn(['id' => self::PP_ORDER_ID, 'status' => $status]);
        $this->messageManager->expects($this->never())->method('addErrorMessage');

        $this->observer()->execute($this->createEvent());
    }

    public function testRefundApiFailureIsReportedWithApiDetail(): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->client->method('refundOrder')
            ->willThrowException(new ApiException('HTTP 400', 400, '{"detail":"Refund period has ended."}'));
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->callback(fn ($message) => str_contains((string) $message, 'Refund period has ended.')));
        $this->logger->expects($this->once())->method('error');

        $this->observer()->execute($this->createEvent());
    }

    public function testRefundResponseWithUnexpectedStatusIsReported(): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->client->method('refundOrder')->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'paid']);
        $this->messageManager->expects($this->once())->method('addErrorMessage');

        $this->observer()->execute($this->createEvent());
    }

    public function testUnsafeStoredOrderIdIsReported(): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->client->method('refundOrder')->willThrowException(new \InvalidArgumentException('unsafe'));
        $this->messageManager->expects($this->once())->method('addErrorMessage');

        $this->observer()->execute($this->createEvent());
    }

    public function testOrderWithoutPayPossibleIdIsNotSentToApi(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->payPossibleOrderId = null;
        $this->client->expects($this->never())->method('refundOrder');

        $this->observer()->execute($this->createEvent());
    }

    public function testRefundIsSentWithTheOrdersWebsiteCredentials(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->client->expects($this->once())->method('refundOrder')
            ->with(self::PP_ORDER_ID, ['items' => []], 2)
            ->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'refunding']);

        $this->observer()->execute($this->createEvent(2));
    }

    public function testOrderMissingFromTheRepositoryIsNotSentToApi(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->orderExists = false;
        $this->client->expects($this->never())->method('refundOrder');

        $this->observer()->execute($this->createEvent());
    }

    /**
     * @param int|null $storeId The credit memo's order's store
     * @return Observer
     */
    private function createEvent(?int $storeId = null): Observer
    {
        $order = $this->partialStub(Order::class, ['getId']);
        $order->method('getId')->willReturn(7);
        $order->setData('store_id', $storeId);
        $creditMemo = $this->createStub(Creditmemo::class);
        $creditMemo->method('getOrder')->willReturn($order);

        $event = $this->partialStub(Event::class);
        $event->setData('creditmemo', $creditMemo);
        $observer = $this->partialStub(Observer::class);
        $observer->setData('event', $event);

        return $observer;
    }
}
