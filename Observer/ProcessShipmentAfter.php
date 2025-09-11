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

class ProcessShipmentAfter implements ObserverInterface
{
    /**
     * @var \PayPossible\PaymentGateway\Logger\Logger
     */
    protected $logger;

    /**
     * @var \Magento\Framework\HTTP\Client\Curl
     */
    protected $curl;

    /**
     * @var \PayPossible\PaymentGateway\Helper\Data
     */
    protected $helper;

    /**
     * @var \Magento\Sales\Model\Service\InvoiceService
     */
    protected $_invoiceService;

    /**
     * @var \Magento\Framework\DB\Transaction
     */
    protected $_transaction;

    /**
     * @var \Magento\Sales\Model\Service\InvoiceService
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
     * @param \PayPossible\PaymentGateway\Logger\Logger $logger
     * @param \Magento\Framework\HTTP\Client\Curl $curl
     * @param \PayPossible\PaymentGateway\Helper\Data $helper
     * @param \Magento\Sales\Model\Service\InvoiceService $invoiceService
     * @param \Magento\Sales\Model\Order\Email\Sender\InvoiceSender $invoiceEmailSender
     * @param \Magento\Framework\DB\Transaction $transaction
     * @param \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface $transactionBuilder
     * @param \Magento\Sales\Model\OrderFactory $orderFactory
     */
    public function __construct(
        \PayPossible\PaymentGateway\Logger\Logger $logger,
        \Magento\Framework\HTTP\Client\Curl $curl,
        \PayPossible\PaymentGateway\Helper\Data $helper,
        \Magento\Sales\Model\Service\InvoiceService $invoiceService,
        \Magento\Sales\Model\Order\Email\Sender\InvoiceSender $invoiceEmailSender,
        \Magento\Framework\DB\Transaction $transaction,
        \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface $transactionBuilder,
        \Magento\Sales\Model\OrderFactory $orderFactory
    ) {
        $this->logger = $logger;
        $this->curl = $curl;
        $this->helper = $helper;
        $this->_invoiceService = $invoiceService;
        $this->_invoiceEmailSender = $invoiceEmailSender;
        $this->_transaction = $transaction;
        $this->transactionBuilder = $transactionBuilder;
        $this->orderFactory = $orderFactory;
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
        $paypossibleOrderId = $getOrderData->getPaypossibleOrderId();
        if ($paypossibleOrderId) {
            $email = $order->getBillingAddress()->getEmail();
            $merchantToken = $this->helper->getConfigValue('merchant_token');
            $merchantId = $this->helper->getConfigValue('merchant_id');
            $merchantName = $this->helper->getConfigValue('merchant_name');
            $merchantAddress = $this->helper->getConfigValue('merchant_address');
            $merchantCity = $this->helper->getConfigValue('merchant_city');
            $merchantState = $this->helper->getConfigValue('merchant_state');
            $merchantEmail = $this->helper->getConfigValue('merchant_email');
            $merchantPhone = $this->helper->getConfigValue('merchant_phone');
            $merchantPostalCode = $this->helper->getConfigValue('merchant_postal_code');

            $lineItems = [];
            foreach ($order->getAllVisibleItems() as $item) {
                $itemQty = (int) $item->getQty();
                $lineItems[] = [
                    "description" => $item->getDescription() ?? $item->getName(),
                    "quantity" => $itemQty,
                    "price" => $item->getPrice(),
                    "sku" =>  $item->getSku()
                ];
            }
            $request = [
                'user' => [
                    'first_name' => $order->getCustomerFirstname(),
                    'last_name' => $order->getCustomerLastname(),
                    'email' => $email
                ],
                'merchant' => [
                    "name" => $merchantName,
                    'code' => $merchantId,
                    'address' => [
                        'street1' => $merchantAddress,
                        'city' => $merchantCity,
                        'state' => $merchantState,
                        'zip' => $merchantPostalCode,
                    ],
                    "email" => [
                        "email" => $merchantEmail
                    ],
                    "phone" => [
                        "number" => $merchantPhone,
                        "primary" => true,
                    ]
                ],
                'lead' => [
                    "amount" => $order->getGrandTotal(),
                    "status" => 'initial',
                ],
                'items' => $lineItems,
            ];
            $getUrl = $this->helper->getApiUrl();
            $apiUrl = "https://$getUrl/api/v1/orders/$paypossibleOrderId/ship/";
            $this->curl->setOption(CURLOPT_RETURNTRANSFER, true);
            $this->curl->setOption(CURLOPT_ENCODING, '');
            $this->curl->setOption(CURLOPT_MAXREDIRS, '10');
            $this->curl->setOption(CURLOPT_TIMEOUT, 0);
            $this->curl->setOption(CURLOPT_FOLLOWLOCATION, true);
            $this->curl->setOption(CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
            $this->curl->setOption(CURLOPT_CUSTOMREQUEST, 'POST');
            $this->curl->setOption(CURLOPT_POST, true);
            $this->curl->addHeader("Content-Type", "application/json");
            $this->curl->addHeader("accept", "application/json");
            $this->curl->addHeader("Authorization", "Token ".$merchantToken);
            $this->curl->post($apiUrl, json_encode($request));
            $jsonResponse = $this->curl->getBody();
            $response = json_decode($jsonResponse, true);
            if ($getOrderData->canInvoice() && $paypossibleOrderId) {
                $transactionId = $this->createTransaction($shipment->getOrderId(), $paypossibleOrderId);
                $invoice = $this->_invoiceService->prepareInvoice($shipment->getOrder());
                $invoice->setRequestedCaptureCase(\Magento\Sales\Model\Order\Invoice::CAPTURE_ONLINE);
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
        }
        
        return $this;
    }

    /**
     * Create transaction for paypossible placed order
     *
     * @param int $orderId
     * @param string $paypossibleOrderId
     */
    public function createTransaction($orderId, $paypossibleOrderId)
    {
        try {
            $order = $this->orderFactory->create()->load($orderId);
            $paypossibleFinalResponse['id'] = $paypossibleOrderId;
            $paypossibleFinalResponse['currency'] = $order->getBaseCurrencyCode();
            $paypossibleFinalResponse['amount'] = $order->getBaseGrandTotal();
            $paypossibleFinalResponse['amount_received'] = $order->getBaseGrandTotal();
            $paypossibleFinalResponse['capture_method'] = \PayPossible\PaymentGateway\Model\PaymentMethod::METHOD_CODE;
            $paypossibleFinalResponse['charge_id'] = $paypossibleOrderId;
            $paypossibleFinalResponse['payment_intent_id'] = $paypossibleOrderId;
            //get payment object from order object
            $payment = $order->getPayment();
            if ($payment != null) {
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
            } else {
                $this->createTransaction($orderId, $paypossibleOrderId);
            }
        } catch (\Exception $e) {
            $this->createTransaction($orderId, $paypossibleOrderId);
        }
    }
}
