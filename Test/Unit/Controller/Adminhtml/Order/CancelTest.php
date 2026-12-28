<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Controller\Adminhtml\Order;

use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PayPossible\PaymentGateway\Controller\Adminhtml\Order\Cancel;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\OrderPayloadBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CancelTest extends TestCase
{
    private const PP_ORDER_ID = '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b';

    /**
     * @var Client|MockObject
     */
    private $client;

    /**
     * @var OrderManagementInterface|MockObject
     */
    private $orderManagement;

    /**
     * @var ManagerInterface|MockObject
     */
    private $messageManager;

    /**
     * @var Order
     */
    private $order;

    /**
     * @var bool
     */
    private $isValidPost = true;

    /**
     * @var string|null
     */
    private $redirectPath;

    /**
     * @var Cancel
     */
    private $controller;

    protected function setUp(): void
    {
        $objectManager = new ObjectManager($this);

        $request = $this->createMock(HttpRequest::class);
        $request->method('isPost')->willReturnCallback(fn () => $this->isValidPost);
        $request->method('getParam')->with('order_id')->willReturn(7);
        $formKeyValidator = $this->createMock(FormKeyValidator::class);
        $formKeyValidator->method('validate')->willReturn(true);

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnCallback(function ($path) use ($redirect) {
            $this->redirectPath = $path;
            return $redirect;
        });
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        $this->messageManager = $this->createMock(ManagerInterface::class);

        $this->order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $this->order->setData(['entity_id' => 7, 'paypossible_order_id' => self::PP_ORDER_ID]);
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('get')->with(7)->willReturn($this->order);

        $this->orderManagement = $this->createMock(OrderManagementInterface::class);
        $this->client = $this->createMock(Client::class);
        $payloadBuilder = $this->createMock(OrderPayloadBuilder::class);
        $payloadBuilder->method('build')->willReturn(['items' => []]);

        $context = $objectManager->getObject(Context::class, [
            'request' => $request,
            'formKeyValidator' => $formKeyValidator,
            'resultRedirectFactory' => $redirectFactory,
            'messageManager' => $this->messageManager,
        ]);
        $this->controller = $objectManager->getObject(Cancel::class, [
            'context' => $context,
            // A real registry: registering the order twice throws, as it does in Magento.
            'coreRegistry' => new Registry(),
            'orderManagement' => $this->orderManagement,
            'orderRepository' => $orderRepository,
            'client' => $this->client,
            'payloadBuilder' => $payloadBuilder,
        ]);
    }

    public function testNonPayPossibleOrderIsCancelledLocally(): void
    {
        $this->order->setData('paypossible_order_id', null);
        $this->client->expects($this->never())->method('cancelOrder');
        $this->orderManagement->expects($this->once())->method('cancel')->with(7);

        $this->controller->execute();

        $this->assertSame('sales/order/view', $this->redirectPath);
    }

    public function testOrderCancelledAtPayPossibleIsCancelledLocally(): void
    {
        $this->client->expects($this->once())->method('cancelOrder')
            ->with(self::PP_ORDER_ID, ['items' => []])
            ->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'cancelling']);
        $this->orderManagement->expects($this->once())->method('cancel')->with(7);
        $this->messageManager->expects($this->never())->method('addErrorMessage');

        $this->controller->execute();
    }

    public function testOrderPayPossibleRefusesToCancelStaysOpen(): void
    {
        $this->client->method('cancelOrder')
            ->willThrowException(new ApiException('HTTP 400', 400, '{"detail":"Order is already paid."}'));
        $this->orderManagement->expects($this->never())->method('cancel');
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->callback(fn ($message) => str_contains((string) $message, 'Order is already paid.')));

        $this->controller->execute();

        $this->assertSame('sales/order/view', $this->redirectPath);
    }

    public function testCancelResponseWithUnexpectedStatusKeepsOrderOpen(): void
    {
        $this->client->method('cancelOrder')->willReturn(['id' => self::PP_ORDER_ID, 'status' => 'approved']);
        $this->orderManagement->expects($this->never())->method('cancel');
        $this->messageManager->expects($this->once())->method('addErrorMessage');

        $this->controller->execute();
    }

    public function testOrderUnknownToPayPossibleCanStillBeCancelledLocally(): void
    {
        // E.g. an order placed by a forged callback before the callback was fixed.
        $this->client->method('cancelOrder')->willThrowException(new ApiException('HTTP 404', 404, '{}'));
        $this->orderManagement->expects($this->once())->method('cancel')->with(7);
        $this->messageManager->expects($this->once())->method('addWarningMessage');

        $this->controller->execute();
    }

    public function testOrderWithUnsafePayPossibleIdCanStillBeCancelledLocally(): void
    {
        $this->order->setData('paypossible_order_id', 'FAKE/../../merchants/1');
        $this->client->method('cancelOrder')->willThrowException(new \InvalidArgumentException('unsafe'));
        $this->orderManagement->expects($this->once())->method('cancel')->with(7);
        $this->messageManager->expects($this->once())->method('addWarningMessage');

        $this->controller->execute();
    }

    public function testInvalidPostRequestCancelsNothing(): void
    {
        $this->isValidPost = false;
        $this->client->expects($this->never())->method('cancelOrder');
        $this->orderManagement->expects($this->never())->method('cancel');

        $this->controller->execute();

        $this->assertSame('sales/*/', $this->redirectPath);
    }
}
