<?php

namespace PayPossible\PaymentGateway\Controller\Payment;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\View\Result\PageFactory;
use Magento\Customer\Model\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;

class Success extends Action implements CsrfAwareActionInterface
{
    /**
     * @var array
     */
    protected $_publicActions = ['success'];
    
    /**
     * @var PageFactory
     */
    protected $_resultPageFactory;
    
    /**
     * @var Magento\Customer\Model\Session
     */
    protected $_customerSession;

    /**
     * @var \Magento\Framework\Session\SessionManagerInterface
     */
    protected $session;

    /**
     * @var \Magento\Checkout\Model\Session
     */
    protected $checkoutSession;

    /**
     * @var \Magento\Quote\Model\QuoteManagement
     */
    protected $quoteManagement;

    /**
     * @var \Magento\Quote\Model\QuoteRepository
     */
    protected $quoteRepository;

    /**
     * @var \Magento\Framework\Message\ManagerInterface
     */
    protected $_messageManager;

    /**
     * @var \Magento\Quote\Model\QuoteFactory
     */
    protected $quoteFactory;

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
     * @param Context $context
     * @param PageFactory $resultPageFactory
     * @param Session $customerSession
     * @param \Magento\Framework\Session\SessionManagerInterface $session
     * @param \Magento\Checkout\Model\Session $checkoutSession
     * @param \Magento\Quote\Model\QuoteManagement $quoteManagement
     * @param \Magento\Quote\Model\QuoteRepository $quoteRepository
     * @param \Magento\Framework\Message\ManagerInterface $messageManager
     * @param \Magento\Quote\Model\QuoteFactory $quoteFactory
     * @param \PayPossible\PaymentGateway\Logger\Logger $logger
     * @param \Magento\Framework\HTTP\Client\Curl $curl
     * @param \PayPossible\PaymentGateway\Helper\Data $helper
     */
    public function __construct(
        Context $context,
        PageFactory $resultPageFactory,
        Session $customerSession,
        \Magento\Framework\Session\SessionManagerInterface $session,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Magento\Quote\Model\QuoteManagement $quoteManagement,
        \Magento\Quote\Model\QuoteRepository $quoteRepository,
        \Magento\Framework\Message\ManagerInterface $messageManager,
        \Magento\Quote\Model\QuoteFactory $quoteFactory,
        \PayPossible\PaymentGateway\Logger\Logger $logger,
        \Magento\Framework\HTTP\Client\Curl $curl,
        \PayPossible\PaymentGateway\Helper\Data $helper
    ) {
        $this->_customerSession = $customerSession;
        $this->_resultPageFactory = $resultPageFactory;
        $this->session = $session;
        $this->checkoutSession = $checkoutSession;
        $this->quoteManagement = $quoteManagement;
        $this->quoteRepository = $quoteRepository;
        $this->_messageManager = $messageManager;
        $this->quoteFactory = $quoteFactory;
        $this->logger = $logger;
        $this->curl = $curl;
        $this->helper = $helper;
        parent::__construct($context);
    }

    /**
     * Get csrf validation exception
     *
     * @param RequestInterface $request
     * @return null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Csrf validation
     *
     * @param RequestInterface $request
     * @return bool
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /**
     * Handle payment success
     */
    public function execute()
    {
        try {
            $payload = $this->getRequest()->getContent();
            $payload = json_decode($payload, true);
            $this->createOrder($payload);
            return $this->resultRedirectFactory->create()->setPath('checkout/onepage/success', ['_current' => true]);
        } catch (\Exception $e) {
            $this->logger->info('success exception '.$e->getMessage());
            $this->_messageManager->addError($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('checkout/cart', ['_current' => true]);
        }
    }
    
    /**
     * Create an order
     *
     * @param array $paramData
     * @return void
     */
    public function createOrder($paramData)
    {
        $quote = $this->checkoutSession->getQuote();
        if ($quote->getCustomerIsGuest()) {
            $quote = $this->quoteFactory->create()->load($paramData['reference_id']);
        }
        $email = $quote->getBillingAddress()->getEmail();
        if ($quote->getBillingAddress()->getEmail() == null) {
            $email = $this->session->getPayPossibleGuestUserEmail();
        }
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
        foreach ($quote->getAllVisibleItems() as $item) {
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
                'first_name' => $quote->getCustomerFirstname(),
                'last_name' => $quote->getCustomerLastname(),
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
                "amount" => $quote->getGrandTotal(),
                "status" => 'initial',
            ],
            'items' => $lineItems,
        ];
        $getUrl = $this->helper->getApiUrl();
        $orderId = $paramData['order_id'];
        $apiUrl = "https://$getUrl/api/v1/orders/$orderId/ship/";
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
        if (!$this->_customerSession->isLoggedIn() && empty($quote->getCustomerId())) {
            $email = $quote->getBillingAddress()->getEmail();
            if ($quote->getBillingAddress()->getEmail() == null) {
                $email = $this->session->getPayPossibleGuestUserEmail();
            }
            $quote->setCustomerId(null)
            ->setCustomerEmail($email)
            ->setCustomerIsGuest(true)
            ->setCustomerGroupId(\Magento\Customer\Model\Group::NOT_LOGGED_IN_ID);
        }
        $payment = $quote->getPayment();
        
        $additionalInfo = [];
        $payment->setMethod(\PayPossible\PaymentGateway\Model\PaymentMethod::METHOD_CODE);
        
        $quote->collectTotals();
        $order = $this->quoteManagement->placeOrder($paramData['reference_id']);

        $this->checkoutSession->setQuoteId(null);
        $quote->setIsActive(false);
        $this->quoteRepository->save($quote);
    }
    
}
