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
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\CartBuilder;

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
     * @var \Magento\Framework\Json\Helper\Data
     */
    protected $jsonHelper;

    /**
     * @var \Magento\Framework\UrlInterface
     */
    protected $_urlBuilder;

    /**
     * @var \PayPossible\PaymentGateway\Logger\Logger
     */
    protected $logger;

    /**
     * @var Client
     */
    private $client;

    /**
     * @var CartBuilder
     */
    private $cartBuilder;

    /**
     * @var CartRepositoryInterface
     */
    private $quoteRepository;

    /**
     * @param Context $context
     * @param \Magento\Framework\Controller\Result\JsonFactory $jsonResultFactory
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     * @param \PayPossible\PaymentGateway\Helper\Data $helper
     * @param \Magento\Sales\Model\OrderFactory $orderFactory
     * @param \Magento\Checkout\Model\Session $checkoutSession
     * @param \Magento\Framework\Session\SessionManagerInterface $session
     * @param \Magento\Framework\Json\Helper\Data $jsonHelper
     * @param \Magento\Framework\Event\Manager $eventManager
     * @param \Magento\Framework\UrlInterface $urlBuilder
     * @param \PayPossible\PaymentGateway\Logger\Logger $logger
     * @param Client $client
     * @param CartBuilder $cartBuilder
     * @param CartRepositoryInterface $quoteRepository
     */
    public function __construct(
        Context $context,
        \Magento\Framework\Controller\Result\JsonFactory $jsonResultFactory,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \PayPossible\PaymentGateway\Helper\Data $helper,
        \Magento\Sales\Model\OrderFactory $orderFactory,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Magento\Framework\Session\SessionManagerInterface $session,
        \Magento\Framework\Json\Helper\Data $jsonHelper,
        \Magento\Framework\Event\Manager $eventManager,
        \Magento\Framework\UrlInterface $urlBuilder,
        \PayPossible\PaymentGateway\Logger\Logger $logger,
        Client $client,
        CartBuilder $cartBuilder,
        CartRepositoryInterface $quoteRepository
    ) {
        $this->_jsonResultFactory = $jsonResultFactory;
        $this->checkoutSession = $checkoutSession;
        $this->session = $session;
        $this->storeManager = $storeManager;
        $this->orderFactory = $orderFactory;
        $this->helper = $helper;
        $this->jsonHelper = $jsonHelper;
        $this->_eventManager = $eventManager;
        $this->_urlBuilder = $urlBuilder;
        $this->logger = $logger;
        $this->client = $client;
        $this->cartBuilder = $cartBuilder;
        $this->quoteRepository = $quoteRepository;
        parent::__construct($context);
    }

    /**
     * Create a PayPossible cart and lead for the checkout quote and return the application URL.
     */
    public function execute()
    {
        $resultJson = $this->_jsonResultFactory->create();
        $resultJson->setHeader('Cache-Control', 'max-age=0, must-revalidate, no-cache, no-store', true);
        $resultJson->setHeader('Pragma', 'no-cache', true);

        $params = $this->getRequest()->getParams();
        $quote = $this->checkoutSession->getQuote();
        $email = $this->getValidEmail($params['email'] ?? '');
        if ($email !== null) {
            // Still read by the success callback until it is rewritten to use the quote's email.
            $this->session->setPayPossibleGuestUserEmail($email);
        }

        try {
            $lead = $this->startApplication($quote, $email);
        } catch (ApiException $e) {
            $this->logger->error(sprintf(
                'PayPossible application failed for quote %s: %s %s',
                $quote->getId(),
                $e->getMessage(),
                $e->getResponseBody()
            ));
            return $resultJson->setData(['error' => self::ERROR_MESSAGE]);
        } catch (LocalizedException $e) {
            $this->logger->error(sprintf(
                'PayPossible application failed for quote %s: %s',
                $quote->getId(),
                $e->getMessage()
            ));
            return $resultJson->setData(['error' => self::ERROR_MESSAGE]);
        }

        // Return only what the checkout script needs to redirect the shopper.
        return $resultJson->setData(['id' => $lead['id'], 'app_url' => $lead['app_url']]);
    }

    /**
     * Create the cart and lead, and bind the lead to the quote.
     *
     * @param Quote $quote
     * @param string|null $email
     * @return array The created lead, with a non-empty id and app_url
     * @throws ApiException
     * @throws LocalizedException
     */
    private function startApplication(Quote $quote, ?string $email): array
    {
        $cart = $this->client->createCart($this->cartBuilder->build($quote));
        if (empty($cart['url'])) {
            throw new ApiException('Cart response has no url', 0, json_encode($cart));
        }

        $lead = $this->client->createLead($this->buildLead($quote, $cart['url'], $email));
        if (empty($lead['id']) || empty($lead['app_url'])) {
            // Don't log the body: a lead carries applicant PII and a login token.
            throw new ApiException('Lead response has no id or app_url');
        }

        $this->bindLeadToQuote($quote, (string) $lead['id'], $email);
        return $lead;
    }

    /**
     * Remember the lead on the quote so the callback can find the quote from PayPossible's data alone.
     *
     * @param Quote $quote
     * @param string $leadId
     * @param string|null $email
     * @return void
     * @throws LocalizedException
     */
    private function bindLeadToQuote(Quote $quote, string $leadId, ?string $email): void
    {
        $quote->setData('paypossible_lead_id', $leadId);
        if (!$quote->getCustomerId() && $email !== null) {
            // The callback is server-to-server and has no session, so a guest's email must live on the quote.
            $quote->setCustomerEmail($email);
        }
        $this->quoteRepository->save($quote);
    }

    /**
     * Build the lead (application) request.
     *
     * @param Quote $quote
     * @param string $cartUrl
     * @param string|null $email
     * @return array
     */
    private function buildLead(Quote $quote, string $cartUrl, ?string $email): array
    {
        $getUrl = $this->helper->getApiUrl();
        $merchantId = $this->helper->getConfigValue('merchant_id');
        $customerAddress = $quote->getShippingAddress();

        return [
            'cart' => [
                "url" => $cartUrl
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
                'email' => $email ?? $quote->getCustomerEmail(),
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
    }

    /**
     * Return the email if it is well-formed, null otherwise.
     *
     * @param mixed $email
     * @return string|null
     */
    private function getValidEmail($email): ?string
    {
        $email = is_string($email) ? trim($email) : '';
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }
}
