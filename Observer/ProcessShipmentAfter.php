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

use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\LocalizedException;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\OrderPayloadBuilder;

/**
 * When the shipment that completes an order is saved, tell PayPossible the order shipped and, once it confirms,
 * invoice the order.
 *
 * PayPossible's ship call is for the whole order and can only be made once. So partial shipments don't reach
 * PayPossible: the order gets a comment, and the shipment that ships the last item tells PayPossible (#46). The #47
 * redesign moves this onto an online capture.
 */
class ProcessShipmentAfter implements ObserverInterface
{
    /**
     * Status PayPossible reports once it has accepted the shipment.
     */
    private const SHIPPED = 'shipped';

    /**
     * Statuses of an order PayPossible already has as shipped, e.g. shipped by 1.1.0 on a partial shipment.
     */
    private const ALREADY_SHIPPED_STATUSES = ['shipped', 'processing', 'paid', 'paid_merchant'];

    /**
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @var \Magento\Sales\Model\Service\InvoiceService
     */
    protected $_invoiceService;

    /**
     * @var \Magento\Framework\DB\Transaction
     */
    protected $_transaction;

    /**
     * @var \Magento\Sales\Model\Order\Email\Sender\InvoiceSender
     */
    protected $_invoiceEmailSender;

    /**
     * @var \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface
     */
    private $transactionBuilder;

    /**
     * @var \Magento\Sales\Model\OrderFactory
     */
    private $orderFactory;

    /**
     * @var Client
     */
    private $client;

    /**
     * @var OrderPayloadBuilder
     */
    private $payloadBuilder;

    /**
     * @var \Magento\Framework\Message\ManagerInterface
     */
    private $messageManager;

    /**
     * @param \Psr\Log\LoggerInterface $logger
     * @param Client $client
     * @param OrderPayloadBuilder $payloadBuilder
     * @param \Magento\Sales\Model\Service\InvoiceService $invoiceService
     * @param \Magento\Sales\Model\Order\Email\Sender\InvoiceSender $invoiceEmailSender
     * @param \Magento\Framework\DB\Transaction $transaction
     * @param \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface $transactionBuilder
     * @param \Magento\Sales\Model\OrderFactory $orderFactory
     * @param \Magento\Framework\Message\ManagerInterface $messageManager
     */
    public function __construct(
        \Psr\Log\LoggerInterface $logger,
        Client $client,
        OrderPayloadBuilder $payloadBuilder,
        \Magento\Sales\Model\Service\InvoiceService $invoiceService,
        \Magento\Sales\Model\Order\Email\Sender\InvoiceSender $invoiceEmailSender,
        \Magento\Framework\DB\Transaction $transaction,
        \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface $transactionBuilder,
        \Magento\Sales\Model\OrderFactory $orderFactory,
        \Magento\Framework\Message\ManagerInterface $messageManager
    ) {
        $this->logger = $logger;
        $this->client = $client;
        $this->payloadBuilder = $payloadBuilder;
        $this->_invoiceService = $invoiceService;
        $this->_invoiceEmailSender = $invoiceEmailSender;
        $this->_transaction = $transaction;
        $this->transactionBuilder = $transactionBuilder;
        $this->orderFactory = $orderFactory;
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
        $shipment = $observer->getEvent()->getShipment();
        /** @var \Magento\Sales\Model\Order $order */
        $order = $shipment->getOrder();
        $getOrderData = $this->orderFactory->create()->load($shipment->getOrderId());
        $paypossibleOrderId = (string) $getOrderData->getPaypossibleOrderId();
        if ($paypossibleOrderId === '') {
            return $this;
        }

        // Shipment::register() has already added this shipment to the order's items, but the order itself is saved
        // after the shipment, so ask the shipment's order rather than the one just loaded from the database.
        if ($order->canShip()) {
            $this->notePartialShipment($order);
            return $this;
        }

        if (!$this->shipAtPayPossible($paypossibleOrderId, $order)) {
            return $this;
        }

        if ($getOrderData->canInvoice()) {
            try {
                $this->invoice($shipment, $getOrderData, $paypossibleOrderId);
            } catch (\Exception $e) {
                $this->logger->error(sprintf(
                    'PayPossible order %s shipped, but invoicing Magento order %s failed: %s',
                    $paypossibleOrderId,
                    $shipment->getOrderId(),
                    $e->getMessage()
                ));
                $this->messageManager->addErrorMessage(__(
                    'PayPossible accepted the shipment, but the invoice could not be created: %1',
                    $e->getMessage()
                ));
            }
        }

        return $this;
    }

    /**
     * Record that PayPossible hasn't been told about a partial shipment.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return void
     */
    private function notePartialShipment($order): void
    {
        $note = __(
            'Partially shipped. PayPossible will be told, and the order invoiced, when the last item ships.'
        );
        // Saved with the order, which Magento saves after the shipment.
        $order->addCommentToStatusHistory($note);
        $this->messageManager->addNoticeMessage($note);
    }

    /**
     * Ask PayPossible whether the order can ship, and if so tell it the order shipped.
     *
     * @param string $paypossibleOrderId
     * @param \Magento\Sales\Model\Order $order
     * @return bool Whether PayPossible has the order as shipped, so it can be invoiced
     */
    private function shipAtPayPossible(string $paypossibleOrderId, $order): bool
    {
        try {
            $paypossibleOrder = $this->client->getOrder($paypossibleOrderId);
        } catch (\InvalidArgumentException $e) {
            return $this->reportNotShipped($paypossibleOrderId, $e->getMessage());
        } catch (ApiException $e) {
            return $this->reportNotShipped(
                $paypossibleOrderId,
                $e->getDetail() ?? $e->getMessage(),
                $e->getResponseBody()
            );
        }

        if (($paypossibleOrder['actions']['ship'] ?? null) === true) {
            return $this->notifyShipped($paypossibleOrderId, $order);
        }

        $status = (string) ($paypossibleOrder['status'] ?? '');
        if (in_array($status, self::ALREADY_SHIPPED_STATUSES, true)) {
            $this->messageManager->addNoticeMessage(__(
                'PayPossible already has this order as shipped, so it was not told again.'
            ));
            return true;
        }
        return $this->reportNotShipped(
            $paypossibleOrderId,
            sprintf('PayPossible does not allow shipping this order (status "%s")', $status),
            json_encode($paypossibleOrder)
        );
    }

    /**
     * Send the shipment to PayPossible.
     *
     * @param string $paypossibleOrderId
     * @param \Magento\Sales\Model\Order $order
     * @return bool Whether PayPossible confirmed the order as shipped
     */
    private function notifyShipped(string $paypossibleOrderId, $order): bool
    {
        try {
            $response = $this->client->shipOrder($paypossibleOrderId, $this->payloadBuilder->build($order));
        } catch (\InvalidArgumentException $e) {
            return $this->reportNotShipped($paypossibleOrderId, $e->getMessage());
        } catch (ApiException $e) {
            return $this->reportNotShipped(
                $paypossibleOrderId,
                $e->getDetail() ?? $e->getMessage(),
                $e->getResponseBody()
            );
        }

        if (($response['status'] ?? null) !== self::SHIPPED) {
            return $this->reportNotShipped(
                $paypossibleOrderId,
                sprintf('PayPossible reports the order as "%s"', $response['status'] ?? ''),
                json_encode($response)
            );
        }
        return true;
    }

    /**
     * Log and show why the order was not invoiced.
     *
     * @param string $paypossibleOrderId
     * @param string $reason
     * @param string $responseBody
     * @return bool Always false
     */
    private function reportNotShipped(string $paypossibleOrderId, string $reason, string $responseBody = ''): bool
    {
        $this->logger->error(sprintf(
            'PayPossible order %s ship failed, order not invoiced: %s %s',
            $paypossibleOrderId,
            $reason,
            $responseBody
        ));
        $this->messageManager->addErrorMessage(__(
            'PayPossible did not accept the shipment, so the order was not invoiced: %1',
            $reason
        ));
        return false;
    }

    /**
     * Invoice the order and record the PayPossible capture.
     *
     * @param \Magento\Sales\Model\Order\Shipment $shipment
     * @param \Magento\Sales\Model\Order $getOrderData
     * @param string $paypossibleOrderId
     * @return void
     * @throws \Exception
     */
    private function invoice($shipment, $getOrderData, string $paypossibleOrderId): void
    {
        $this->createTransaction($shipment->getOrderId(), $paypossibleOrderId);
        $invoice = $this->_invoiceService->prepareInvoice($shipment->getOrder());
        // The money moves when PayPossible processes the ship call above, not through a Magento capture, so record
        // the invoice as captured offline. (CAPTURE_ONLINE also ends up paid today, but only because the method
        // isn't a gateway; offline stays correct if it becomes one.)
        $invoice->setRequestedCaptureCase(\Magento\Sales\Model\Order\Invoice::CAPTURE_OFFLINE);
        $invoice->register();
        $invoice->save();
        $invoice->getOrder()->setIsInProcess(true);
        //send notification code
        $getOrderData->addStatusHistoryComment(
            __('Notified customer about invoice #%1.', $invoice->getId())
        )
        ->setIsCustomerNotified(true)
        ->setState(\Magento\Sales\Model\Order::STATE_COMPLETE)
        ->setStatus(\Magento\Sales\Model\Order::STATE_COMPLETE)
        ->save();
        $transactionSave = $this->_transaction->addObject(
            $invoice
        )->addObject(
            $invoice->getOrder()
        );
        $transactionSave->save();
        $this->_invoiceEmailSender->send($invoice);
    }

    /**
     * Create transaction for paypossible placed order
     *
     * @param int $orderId
     * @param string $paypossibleOrderId
     * @return string The transaction id
     * @throws LocalizedException When the order has no payment
     */
    public function createTransaction($orderId, $paypossibleOrderId)
    {
        $order = $this->orderFactory->create()->load($orderId);
        $payment = $order->getPayment();
        if ($payment === null) {
            // This used to call itself again, recursing forever.
            throw new LocalizedException(__('Order %1 has no payment to record the PayPossible capture on.', $orderId));
        }

        $paypossibleFinalResponse['id'] = $paypossibleOrderId;
        $paypossibleFinalResponse['currency'] = $order->getBaseCurrencyCode();
        $paypossibleFinalResponse['amount'] = $order->getBaseGrandTotal();
        $paypossibleFinalResponse['amount_received'] = $order->getBaseGrandTotal();
        $paypossibleFinalResponse['capture_method'] = \PayPossible\PaymentGateway\Model\PaymentMethod::METHOD_CODE;
        $paypossibleFinalResponse['charge_id'] = $paypossibleOrderId;
        $paypossibleFinalResponse['payment_intent_id'] = $paypossibleOrderId;
        $payment->setLastTransId($paypossibleOrderId);
        $payment->setTransactionId($paypossibleOrderId);
        $payment->setAdditionalInformation(
            [\Magento\Sales\Model\Order\Payment\Transaction::RAW_DETAILS => (array) $paypossibleFinalResponse]
        );
        $formatedPrice = $order->getBaseCurrency()->formatTxt(
            $order->getGrandTotal()
        );

        $message = __('The authorized amount is %1.', $formatedPrice);
        //get the object of builder class
        $trans = $this->transactionBuilder;
        $transaction = $trans->setPayment($payment)
        ->setOrder($order)
        ->setTransactionId($paypossibleOrderId)
        ->setAdditionalInformation(
            [\Magento\Sales\Model\Order\Payment\Transaction::RAW_DETAILS => (array) $paypossibleFinalResponse]
        )
        ->setFailSafe(true)
        //build method creates the transaction and returns the object
        ->build(\Magento\Sales\Model\Order\Payment\Transaction::TYPE_CAPTURE);

        $payment->addTransactionCommentsToOrder(
            $transaction,
            $message
        );
        $payment->save();
        $order->save();
        return $transaction->save()->getTransactionId();
    }
}
