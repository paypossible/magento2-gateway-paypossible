<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */
namespace PayPossible\PaymentGateway\Controller\Payment;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\ResultFactory;
use Magento\Catalog\Model\Product\Type as ProductType;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable as ConfigurableType;

class GetCart extends Action
{
    /**
     * Shown to the shopper when the application can't be started. API details are logged, not returned.
     */
    public const ERROR_MESSAGE = 'Unable to start the PayPossible application. Please try again.';

    /**
     * @var \Magento\Checkout\Model\Session
     */
    protected $checkoutSession;

    /**
     * @var \Magento\Framework\Controller\Result\JsonFactory
     */
    protected $_jsonResultFactory;

    /**
     * @var eventManager
     */
    protected $_eventManager;

    /**
     * @var \Magento\Framework\Session\SessionManagerInterface
     */
    protected $session;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var \Magento\Sales\Model\OrderFactory
     */
    protected $orderFactory;

    /**
     * @var \PayPossible\PaymentGateway\Helper\Data
     */
    protected $helper;

    /**
     * @var \Magento\Quote\Model\ResourceModel\Quote\Item\CollectionFactory
     */
    protected $itemCollection;

    /**
     * @var \Magento\Framework\Json\Helper\Data
     */
    protected $jsonHelper;

    /**
     * @var \Magento\Framework\HTTP\Client\Curl
     */
    protected $curl;

    /**
     * @var \Magento\Framework\UrlInterface
     */
    protected $_urlBuilder;

    /**
     * @var \PayPossible\PaymentGateway\Logger\Logger
     */
    protected $logger;

    /**
     * @param Context $context
     * @param \Magento\Framework\Controller\Result\JsonFactory $jsonResultFactory
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     * @param \PayPossible\PaymentGateway\Helper\Data $helper
     * @param \Magento\Sales\Model\OrderFactory $orderFactory
     * @param \Magento\Checkout\Model\Session $checkoutSession
     * @param \Magento\Framework\Session\SessionManagerInterface $session
     * @param \Magento\Quote\Model\ResourceModel\Quote\Item\CollectionFactory $itemCollection
     * @param \Magento\Framework\Json\Helper\Data $jsonHelper
     * @param \Magento\Framework\Event\Manager $eventManager
     * @param \Magento\Framework\HTTP\Client\Curl $curl
     * @param \Magento\Framework\UrlInterface $urlBuilder
     * @param \PayPossible\PaymentGateway\Logger\Logger $logger
     */
    public function __construct(
        Context $context,
        \Magento\Framework\Controller\Result\JsonFactory $jsonResultFactory,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \PayPossible\PaymentGateway\Helper\Data $helper,
        \Magento\Sales\Model\OrderFactory $orderFactory,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Magento\Framework\Session\SessionManagerInterface $session,
        \Magento\Quote\Model\ResourceModel\Quote\Item\CollectionFactory $itemCollection,
        \Magento\Framework\Json\Helper\Data $jsonHelper,
        \Magento\Framework\Event\Manager $eventManager,
        \Magento\Framework\HTTP\Client\Curl $curl,
        \Magento\Framework\UrlInterface $urlBuilder,
        \PayPossible\PaymentGateway\Logger\Logger $logger
    ) {
        $this->_jsonResultFactory = $jsonResultFactory;
        $this->checkoutSession = $checkoutSession;
        $this->session = $session;
        $this->storeManager = $storeManager;
        $this->orderFactory = $orderFactory;
        $this->helper = $helper;
        $this->itemCollection = $itemCollection;
        $this->jsonHelper = $jsonHelper;
        $this->_eventManager = $eventManager;
        $this->curl = $curl;
        $this->_urlBuilder = $urlBuilder;
        $this->logger = $logger;
        parent::__construct($context);
    }

    /**
     * Create paypossible cart data object
     */
    public function execute()
    {
        $resultJson = $this->_jsonResultFactory->create();
        $resultJson->setHeader('Cache-Control', 'max-age=0, must-revalidate, no-cache, no-store', true);
        $resultJson->setHeader('Pragma', 'no-cache', true);

        $params = $this->getRequest()->getParams();
        $quote = $this->checkoutSession->getQuote();
        $customerAddress = $quote->getShippingAddress();
        if (isset($params['email']) && $params['email'] != "") {
            $this->session->setPayPossibleGuestUserEmail($params['email']);
        }
        $getUrl = $this->helper->getApiUrl();
        $apiUrl = "https://$getUrl/api/v1/carts/";
        $merchantToken = $this->helper->getConfigValue('merchant_token');
        $merchantId = $this->helper->getConfigValue('merchant_id');
        $lineItems = [];
        $name = [];
        $finalAmount = 0;
        $totalDiscount = 0;
        $totalTax = 0;
        foreach ($quote->getAllVisibleItems() as $item) {
            $product = $item->getProductOptions();
            $paypossibleAmount = $this->getItemFinalAmount($item);
            if ($paypossibleAmount) {
                $totalDiscount += $item->getDiscountAmount();
                $totalTax += $item->getTaxAmount();
                $itemQty = (int) $item->getQty();
                $lineItems[] = [
                    "name" => $item->getName(),
                    "description" => $item->getDescription() ?? $item->getName(),
                    "price" => $paypossibleAmount,
                    "sku" =>  $item->getSku(),
                    "quantity" => $itemQty
                ];
            }
        }
        $shippingAmount = round($quote->getShippingAddress()->getShippingAmount());
        $request = [
            'items' => $lineItems,
            'shipping' => $shippingAmount,
            'discount' => $totalDiscount,
            'tax' => $totalTax,
            'reference_id' => $quote->getId(),
        ];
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
        $this->curl->post($apiUrl, json_encode($request));
        $jsonResponse = $this->curl->getBody();
        $response = json_decode($jsonResponse, true);
        if (!is_array($response) || empty($response['url'])) {
            $this->logger->error(
                sprintf('PayPossible cart creation failed (HTTP %s): %s', $this->curl->getStatus(), $jsonResponse)
            );
            return $resultJson->setData(['error' => self::ERROR_MESSAGE]);
        }

        $apiUrl = "https://$getUrl/api/v1/leads/";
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
        $request = [
            'cart' => [
                "url" => $response['url']
            ],
            'merchant' => [
                'url' => "https://$getUrl/api/v1/merchants/".$merchantId.'/'
            ],
            'reference_id' => $quote->getId(),
            "agree" => true,
            "purpose" => "large_purchases",
            'personal' => [
                'first_name' => $quote->getCustomerFirstname(),
                'last_name' => $quote->getCustomerLastname(),
                'email' => $params['email'],
                'phone' => $customerAddress->getTelephone(),
            ],
            'address' => [
                'street1' => $customerAddress->getStreet()[0],
                'street2' => $customerAddress->getStreet()[1] ?? $customerAddress->getStreet()[0],
                'city' => $customerAddress->getCity(),
                'state' => $customerAddress->getRegionCode(),
                'zip' => $customerAddress->getPostcode(),
            ],
            'ip_address' => $quote->getRemoteIp(),
            'channel' => 'magento2',
            'callback_url' => $this->_urlBuilder->getUrl("paypossible/payment/success", ['_secure' => true]),
            'cancel_url' => $this->_urlBuilder->getUrl("paypossible/payment/cancel", ['_secure' => true]),
            'redirect_url' => $this->_urlBuilder->getUrl("paypossible/payment/redirect", ['_secure' => true])
        ];
        $this->curl->post($apiUrl, json_encode($request));
        $jsonResponse = $this->curl->getBody();
        $response = json_decode($jsonResponse, true);
        if (!is_array($response) || empty($response['id']) || empty($response['app_url'])) {
            $this->logger->error(
                sprintf('PayPossible lead creation failed (HTTP %s): %s', $this->curl->getStatus(), $jsonResponse)
            );
            return $resultJson->setData(['error' => self::ERROR_MESSAGE]);
        }

        // The lead response carries applicant PII, the callback URL and a login token: return only
        // what the checkout script needs to redirect the shopper.
        return $resultJson->setData(['id' => $response['id'], 'app_url' => $response['app_url']]);
    }

    /**
     * Get item total amount
     *
     * @param object $item
     * @return int
     */
    public function getItemFinalAmount($item)
    {
        $itemAmount = 0;
        $itemAmount = $item->getRowTotal() - $item->getDiscountAmount() + $item->getTaxAmount();

        if ($item->getProductType() == ConfigurableType::TYPE_CODE) {
            $itemAmount = 0;
            $itemAmount = $item->getRowTotal() - $item->getDiscountAmount() + $item->getTaxAmount();

            $quoteChildItem = $this->itemCollection->create()
                ->addFieldToFilter('parent_item_id', $item->getItemId());
            foreach ($quoteChildItem as $childItem) {
                $itemAmount += $childItem->getRowTotal() - $childItem->getDiscountAmount() + $childItem->getTaxAmount();
            }
        } elseif ($item->getProductType() == ProductType::TYPE_BUNDLE) {
            $itemAmount = 0;
            $quoteChildItem = $this->itemCollection->create()
                ->addFieldToFilter('parent_item_id', $item->getItemId());
            foreach ($quoteChildItem as $childItem) {
                $itemAmount += $childItem->getRowTotal() - $childItem->getDiscountAmount() + $childItem->getTaxAmount();
            }
        }
        return $itemAmount;
    }
}
