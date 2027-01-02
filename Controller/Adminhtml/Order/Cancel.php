<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */
namespace PayPossible\PaymentGateway\Controller\Adminhtml\Order;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Response\Http\FileFactory;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Registry;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\View\Result\LayoutFactory;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\Config;
use PayPossible\PaymentGateway\Model\OrderPayloadBuilder;
use Psr\Log\LoggerInterface;

/**
 * Replaces the admin order Cancel action: PayPossible orders are cancelled at PayPossible first.
 */
class Cancel extends \Magento\Sales\Controller\Adminhtml\Order implements HttpPostActionInterface
{
    /**
     * The same ACL resource as core's Cancel action. Without it, the parent's Magento_Sales::sales_order applies,
     * which would let roles that may only view orders cancel them.
     */
    public const ADMIN_RESOURCE = 'Magento_Sales::cancel';

    /**
     * Statuses PayPossible reports once it has accepted a cancellation.
     */
    private const ACCEPTED_STATUSES = ['cancelling', 'cancelled'];

    /**
     * @var Client
     */
    private $client;

    /**
     * @var OrderPayloadBuilder
     */
    private $payloadBuilder;

    /**
     * @param Action\Context $context
     * @param Registry $coreRegistry
     * @param FileFactory $fileFactory
     * @param InlineInterface $translateInline
     * @param PageFactory $resultPageFactory
     * @param JsonFactory $resultJsonFactory
     * @param LayoutFactory $resultLayoutFactory
     * @param RawFactory $resultRawFactory
     * @param OrderManagementInterface $orderManagement
     * @param OrderRepositoryInterface $orderRepository
     * @param LoggerInterface $logger
     * @param Client $client
     * @param OrderPayloadBuilder $payloadBuilder
     */
    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        Registry $coreRegistry,
        FileFactory $fileFactory,
        InlineInterface $translateInline,
        PageFactory $resultPageFactory,
        JsonFactory $resultJsonFactory,
        LayoutFactory $resultLayoutFactory,
        RawFactory $resultRawFactory,
        OrderManagementInterface $orderManagement,
        OrderRepositoryInterface $orderRepository,
        LoggerInterface $logger,
        Client $client,
        OrderPayloadBuilder $payloadBuilder
    ) {
        $this->client = $client;
        $this->payloadBuilder = $payloadBuilder;
        parent::__construct(
            $context,
            $coreRegistry,
            $fileFactory,
            $translateInline,
            $resultPageFactory,
            $resultJsonFactory,
            $resultLayoutFactory,
            $resultRawFactory,
            $orderManagement,
            $orderRepository,
            $logger
        );
    }

    /**
     * Cancel order
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        if (!$this->isValidPostRequest()) {
            $this->messageManager->addErrorMessage(__('You have not canceled the item.'));
            return $resultRedirect->setPath('sales/*/');
        }
        // Once only: _initOrder() registers the order, and registering it twice throws.
        $order = $this->_initOrder();
        // _initOrder() returns false when there's no such order, otherwise the repository's Order model.
        if (!$order instanceof \Magento\Sales\Model\Order) {
            return $resultRedirect->setPath('sales/*/');
        }

        $paypossibleOrderId = (string) $order->getPaypossibleOrderId();
        if ($paypossibleOrderId !== '' && !$this->cancelAtPayPossible($order, $paypossibleOrderId)) {
            return $resultRedirect->setPath('sales/order/view', ['order_id' => $order->getId()]);
        }

        try {
            $this->orderManagement->cancel($order->getEntityId());
            $this->messageManager->addSuccessMessage(__('You canceled the order.'));
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Exception $e) {
            $this->messageManager->addErrorMessage(__('You have not canceled the item.'));
            $this->logger->critical($e);
        }
        return $resultRedirect->setPath('sales/order/view', ['order_id' => $order->getId()]);
    }

    /**
     * Cancel the order at PayPossible.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $paypossibleOrderId
     * @return bool Whether the order may be cancelled in Magento
     */
    private function cancelAtPayPossible($order, string $paypossibleOrderId): bool
    {
        try {
            $response = $this->client->cancelOrder(
                $paypossibleOrderId,
                $this->payloadBuilder->build($order),
                Config::storeIdOf($order)
            );
        } catch (\InvalidArgumentException $e) {
            // Nothing PayPossible could hold, e.g. an id stored by a forged callback: don't trap the order open.
            return $this->allowLocalCancel(__(
                'The stored PayPossible order id is not valid, so the order was cancelled in Magento only.'
            ));
        } catch (ApiException $e) {
            if ($e->getHttpStatus() === 404) {
                return $this->allowLocalCancel(__(
                    'PayPossible has no order %1, so the order was cancelled in Magento only.',
                    $paypossibleOrderId
                ));
            }
            $this->logger->error(sprintf(
                'PayPossible order %s cancel failed: %s %s',
                $paypossibleOrderId,
                $e->getMessage(),
                $e->getResponseBody()
            ));
            $this->messageManager->addErrorMessage(__(
                'PayPossible did not cancel the order, so it was not cancelled: %1',
                $e->getDetail() ?? $e->getMessage()
            ));
            return false;
        }

        if (!in_array($response['status'] ?? null, self::ACCEPTED_STATUSES, true)) {
            $this->messageManager->addErrorMessage(__(
                'PayPossible reports the order as "%1", so it was not cancelled.',
                $response['status'] ?? ''
            ));
            return false;
        }
        return true;
    }

    /**
     * Warn that PayPossible had nothing to cancel, and let the Magento cancel go ahead.
     *
     * @param \Magento\Framework\Phrase $warning
     * @return bool Always true
     */
    private function allowLocalCancel($warning): bool
    {
        $this->messageManager->addWarningMessage($warning);
        return true;
    }
}
