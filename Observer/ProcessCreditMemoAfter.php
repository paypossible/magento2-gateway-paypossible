<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\Config;
use PayPossible\PaymentGateway\Model\OrderPayloadBuilder;
use PayPossible\PaymentGateway\Plugin\OrderRepositoryPlugin;

/**
 * On credit memo, ask PayPossible to refund the order and tell the admin when it doesn't.
 *
 * PayPossible refunds the whole order. Plugin\RefundAdapterPlugin refuses any credit memo that isn't the order's
 * first, full refund, or that PayPossible doesn't allow, before it is saved, so this only sees refunds PayPossible
 * should accept.
 */
class ProcessCreditMemoAfter implements ObserverInterface
{
    /**
     * Statuses PayPossible reports once it has accepted a refund.
     */
    private const ACCEPTED_STATUSES = ['refunding', 'refunded'];

    /**
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @var Client
     */
    private $client;

    /**
     * @var OrderPayloadBuilder
     */
    private $payloadBuilder;

    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @var \Magento\Framework\Message\ManagerInterface
     */
    private $messageManager;

    /**
     * @param \Psr\Log\LoggerInterface $logger
     * @param Client $client
     * @param OrderPayloadBuilder $payloadBuilder
     * @param OrderRepositoryInterface $orderRepository
     * @param \Magento\Framework\Message\ManagerInterface $messageManager
     */
    public function __construct(
        \Psr\Log\LoggerInterface $logger,
        Client $client,
        OrderPayloadBuilder $payloadBuilder,
        OrderRepositoryInterface $orderRepository,
        \Magento\Framework\Message\ManagerInterface $messageManager
    ) {
        $this->logger = $logger;
        $this->client = $client;
        $this->payloadBuilder = $payloadBuilder;
        $this->orderRepository = $orderRepository;
        $this->messageManager = $messageManager;
    }

    /**
     * Execute observer
     *
     * @param \Magento\Framework\Event\Observer $observer
     * @return $this
     */
    public function execute(\Magento\Framework\Event\Observer $observer)
    {
        $creditMemo = $observer->getEvent()->getCreditmemo();
        /** @var \Magento\Sales\Model\Order $order */
        $order = $creditMemo->getOrder();
        try {
            $storedOrder = $this->orderRepository->get((int) $order->getId());
        } catch (NoSuchEntityException $e) {
            return $this;
        }
        $paypossibleOrderId = $storedOrder instanceof DataObject
            ? (string) $storedOrder->getData(OrderRepositoryPlugin::FIELD_NAME)
            : '';
        if ($paypossibleOrderId === '') {
            return $this;
        }

        try {
            $response = $this->client->refundOrder(
                $paypossibleOrderId,
                $this->payloadBuilder->build($order),
                Config::storeIdOf($order)
            );
        } catch (\InvalidArgumentException $e) {
            return $this->reportNotRefunded($paypossibleOrderId, $e->getMessage());
        } catch (ApiException $e) {
            return $this->reportNotRefunded(
                $paypossibleOrderId,
                $e->getDetail() ?? $e->getMessage(),
                $e->getResponseBody()
            );
        }

        if (!in_array($response['status'] ?? null, self::ACCEPTED_STATUSES, true)) {
            return $this->reportNotRefunded(
                $paypossibleOrderId,
                sprintf('PayPossible reports the order as "%s"', $response['status'] ?? ''),
                json_encode($response)
            );
        }
        return $this;
    }

    /**
     * Log and show that PayPossible did not accept the refund. The credit memo itself is already saved.
     *
     * @param string $paypossibleOrderId
     * @param string $reason
     * @param string $responseBody
     * @return $this
     */
    private function reportNotRefunded(string $paypossibleOrderId, string $reason, string $responseBody = '')
    {
        $this->logger->error(sprintf(
            'PayPossible order %s refund failed: %s %s',
            $paypossibleOrderId,
            $reason,
            $responseBody
        ));
        $this->messageManager->addErrorMessage(__(
            'The credit memo was saved, but PayPossible did not accept the refund: %1',
            $reason
        ));
        return $this;
    }
}
