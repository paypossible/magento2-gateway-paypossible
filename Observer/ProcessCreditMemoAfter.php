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

class ProcessCreditMemoAfter implements ObserverInterface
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
     * @var \Magento\Framework\Message\ManagerInterface
     */
    private $messageManager;

    /**
     * @param \PayPossible\PaymentGateway\Logger\Logger $logger
     * @param \Magento\Framework\HTTP\Client\Curl $curl
     * @param \PayPossible\PaymentGateway\Helper\Data $helper
     * @param \Magento\Sales\Model\Service\InvoiceService $invoiceService
     * @param \Magento\Sales\Model\Order\Email\Sender\InvoiceSender $invoiceEmailSender
     * @param \Magento\Framework\DB\Transaction $transaction
     * @param \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface $transactionBuilder
     * @param \Magento\Sales\Model\OrderFactory $orderFactory
     * @param \Magento\Framework\Message\ManagerInterface $messageManager
     */
    public function __construct(
        \PayPossible\PaymentGateway\Logger\Logger $logger,
        \Magento\Framework\HTTP\Client\Curl $curl,
        \PayPossible\PaymentGateway\Helper\Data $helper,
        \Magento\Sales\Model\Service\InvoiceService $invoiceService,
        \Magento\Sales\Model\Order\Email\Sender\InvoiceSender $invoiceEmailSender,
        \Magento\Framework\DB\Transaction $transaction,
        \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface $transactionBuilder,
        \Magento\Sales\Model\OrderFactory $orderFactory,
        \Magento\Framework\Message\ManagerInterface $messageManager
    ) {
        $this->logger = $logger;
        $this->curl = $curl;
        $this->helper = $helper;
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
        $creditMemo = $observer->getEvent()->getCreditmemo();
        /** @var \Magento\Sales\Model\Order $order */
        $order = $creditMemo->getOrder();
        $getOrderData = $this->orderFactory->create()->load($order->getId());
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
            $apiUrl = "https://$getUrl/api/v1/orders/$paypossibleOrderId/refund/";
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
            $this->logger->info("jsonResponse => ". $jsonResponse);
            $response = json_decode($jsonResponse, true);
            if (isset($response['detail'])) {
                $this->messageManager->addError(__($response['detail']));
            }
        }
        return $this;
    }
}
