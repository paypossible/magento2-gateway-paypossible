<?php
namespace PayPossible\PaymentGateway\Model;

use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Framework\UrlInterface;

class Gateway extends AbstractMethod
{
    /**
     * @var string
     */
    protected $_code = 'paypossible_gateway';

    /**
     * @var bool
     */
    protected $_isInitializeNeeded = true;

    /**
     * @var bool
     */
    protected $_isGateway = true;

    /**
     * @var bool
     */
    protected $_canAuthorize = true;

    /**
     * @var bool
     */
    protected $_canCapture = true;

    /**
     * @var bool
     */
    protected $_canRefund = true;

    /**
     * @var UrlInterface
     */
    protected $urlBuilder;

    /**
     * Construct the gateway
     */
    public function __construct(
        \Magento\Framework\Model\Context $context,
        \Magento\Framework\Registry $registry,
        \Magento\Framework\Api\ExtensionAttributesFactory $extensionFactory,
        \Magento\Framework\Api\AttributeValueFactory $customAttributeFactory,
        \Magento\Payment\Helper\Data $paymentData,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Magento\Payment\Model\Method\Logger $logger,
        UrlInterface $urlBuilder
    ) {
        parent::__construct(
            $context,
            $registry,
            $extensionFactory,
            $customAttributeFactory,
            $paymentData,
            $scopeConfig,
            $logger
        );
        $this->urlBuilder = $urlBuilder;
    }

    /**
     * Initilaize gateway
     */
    public function initialize($paymentAction, $stateObject)
    {
        // Initialize the payment
        $order = $this->getInfoInstance()->getOrder();
        $cartData = $this->createCart($order);
        $applicationData = $this->createApplication($cartData, $order);

        // Redirect customer to the URL returned by PayPossible API
        return [
            'redirect' => $applicationData['app_url']
        ];
    }

    private function getCallbackUrl()
    {
        return $this->urlBuilder->getUrl('paypossible/callback/index', ['_secure' => true]);
    }

    private function getCancelUrl()
    {
        return $this->urlBuilder->getUrl('paypossible/callback/cancel', ['_secure' => true]);
    }

    private function getRedirectUrl()
    {
        return $this->urlBuilder->getUrl('checkout/onepage/success', ['_secure' => true]);
    }

    private function createCart($order)
    {
        // Build request to PayPossible API for cart creation
        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $items[] = [
                'description' => $item->getName(),
                'quantity' => $item->getQtyOrdered(),
                'price' => $item->getPrice(),
                'sku' => $item->getSku()
            ];
        }

        $postData = [
            'items' => $items,
            'discount' => $order->getDiscountAmount(),
            'reference_id' => $order->getIncrementId(),
            'shipping' => $order->getShippingAmount(),
            'tax' => $order->getTaxAmount(),
        ];

        $domain = $this->getConfigData('test_mode') ? $this->getConfigData('test_domain') : $this->getConfigData('live_domain');
        $url = "https://$domain/api/v1/cart/";

        // Send request to PayPossible
        $response = $this->sendRequest('POST', $url, $postData);
        return $response['url'];
    }

    private function createApplication($cartUrl, $order)
    {
        // Build request to PayPossible API for application creation
        $postData = [
            'cart' => ['url' => $cartUrl],
            'merchant' => ['url' => "https://$domain/api/v1/merchants/$this->getConfigData('merchant_id')/"],
            'agree' => true,
            'purpose' => 'large_purchases',
            'personal' => [
                'first_name' => $order->getCustomerFirstname(),
                'last_name' => $order->getCustomerLastname(),
                'phone' => $order->getBillingAddress()->getTelephone(),
                'email' => $order->getCustomerEmail(),
            ],
            'address' => [
                'street1' => $order->getBillingAddress()->getStreetLine(1),
                'street2' => $order->getBillingAddress()->getStreetLine(2),
                'city' => $order->getBillingAddress()->getCity(),
                'state' => $order->getBillingAddress()->getRegionCode(),
                'zip' => $order->getBillingAddress()->getPostcode(),
            ],
            'ip_address' => $_SERVER['REMOTE_ADDR'],
            'callback_url' => $this.getCallbackUrl(),
            'cancel_url' => $this->getCancelUrl(),
            'redirect_url' => $this->getRedirectUrl()
        ];

        $domain = $this->getConfigData('test_mode') ? $this->getConfigData('test_domain') : $this->getConfigData('live_domain');
        $url = "https://$domain/api/v1/leads/";

        // Send request to PayPossible
        $response = $this->sendRequest('POST', $url, $postData, $this->getConfigData('merchant_token'));
        return $response;
    }

    private function sendRequest($method, $url, $data, $token = null)
    {
        $client = new \Zend_Http_Client($url);
        $client->setMethod($method);
        if ($token) {
            $client->setHeaders('Authorization', "Token $token");
        }
        $client->setRawData(json_encode($data), 'application/json');
        $response = $client->request();
        return json_decode($response->getBody(), true);
    }
}