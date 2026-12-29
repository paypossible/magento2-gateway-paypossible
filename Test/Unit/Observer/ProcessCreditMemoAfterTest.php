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
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\OrderFactory;
use Psr\Log\LoggerInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\OrderPayloadBuilder;
use PayPossible\PaymentGateway\Observer\ProcessCreditMemoAfter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ProcessCreditMemoAfterTest extends TestCase
{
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
     * @var ProcessCreditMemoAfter
     */
    private $observer;

    protected function setUp(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $orderFactory = $this->createMock(OrderFactory::class);
        $orderFactory->method('create')->willReturnCallback(function () {
            $order = $this->getMockBuilder(Order::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['load'])
                ->getMock();
            $order->method('load')->willReturnSelf();
            $order->setData('paypossible_order_id', $this->payPossibleOrderId);
            return $order;
        });

        $payloadBuilder = $this->createMock(OrderPayloadBuilder::class);
        $payloadBuilder->method('build')->willReturn(['items' => []]);

        $this->observer = new ProcessCreditMemoAfter(
            $this->logger,
            $this->client,
            $payloadBuilder,
            $orderFactory,
            $this->messageManager
        );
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
        $this->client->expects($this->once())->method('refundOrder')
            ->with(self::PP_ORDER_ID, ['items' => []])
            ->willReturn(['id' => self::PP_ORDER_ID, 'status' => $status]);
        $this->messageManager->expects($this->never())->method('addErrorMessage');

        $this->observer->execute($this->createEvent());
    }

    public function testRefundApiFailureIsReportedWithApiDetail(): void
    {
        $this->client->method('refundOrder')
            ->willThrowException(new ApiException('HTTP 400', 400, '{"detail":"Refund period has ended."}'));
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->callback(fn ($message) => str_contains((string) $message, 'Refund period has ended.')));
        $this->logger->expects($this->once())->method('error');

        $this->observer->execute($this->createEvent());
    }

    public function testRefundResponseWithUnexpectedStatusIsReported(): void
    {
        $this->client->method('refundOrder')->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'paid']);
        $this->messageManager->expects($this->once())->method('addErrorMessage');

        $this->observer->execute($this->createEvent());
    }

    public function testUnsafeStoredOrderIdIsReported(): void
    {
        $this->client->method('refundOrder')->willThrowException(new \InvalidArgumentException('unsafe'));
        $this->messageManager->expects($this->once())->method('addErrorMessage');

        $this->observer->execute($this->createEvent());
    }

    public function testOrderWithoutPayPossibleIdIsNotSentToApi(): void
    {
        $this->payPossibleOrderId = null;
        $this->client->expects($this->never())->method('refundOrder');

        $this->observer->execute($this->createEvent());
    }

    /**
     * @return Observer
     */
    private function createEvent(): Observer
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->onlyMethods(['getId'])->getMock();
        $order->method('getId')->willReturn(7);
        $creditMemo = $this->createMock(Creditmemo::class);
        $creditMemo->method('getOrder')->willReturn($order);

        $event = $this->getMockBuilder(Event::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $event->setData('creditmemo', $creditMemo);
        $observer = $this->getMockBuilder(Observer::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $observer->setData('event', $event);

        return $observer;
    }
}
