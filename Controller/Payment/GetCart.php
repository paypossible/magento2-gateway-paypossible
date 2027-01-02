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
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\CartBuilder;
use PayPossible\PaymentGateway\Model\PaymentMethod;

/**
 * Start the PayPossible application for the checkout quote: create the cart and lead, and bind the lead to the quote.
 *
 * POST only, with the form key, and only for an active quote whose payment method is PayPossible. Otherwise any page
 * could send a shopper's browser here mid-application and rebind their quote to a new lead, so the callback for their
 * real approval would find no quote (#21).
 */
class GetCart extends Action implements HttpPostActionInterface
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
     * @var \Magento\Framework\Event\ManagerInterface
     */
    protected $_eventManager;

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
     * @var \Psr\Log\LoggerInterface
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
     * @var FormKeyValidator
     */
    private $formKeyValidator;

    /**
     * @param Context $context
     * @param \Magento\Framework\Controller\Result\JsonFactory $jsonResultFactory
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     * @param \PayPossible\PaymentGateway\Helper\Data $helper
     * @param \Magento\Sales\Model\OrderFactory $orderFactory
     * @param \Magento\Checkout\Model\Session $checkoutSession
     * @param \Magento\Framework\Json\Helper\Data $jsonHelper
     * @param \Magento\Framework\Event\Manager $eventManager
     * @param \Magento\Framework\UrlInterface $urlBuilder
     * @param \Psr\Log\LoggerInterface $logger
     * @param Client $client
     * @param CartBuilder $cartBuilder
     * @param CartRepositoryInterface $quoteRepository
     * @param FormKeyValidator $formKeyValidator
     */
    public function __construct(
        Context $context,
        \Magento\Framework\Controller\Result\JsonFactory $jsonResultFactory,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \PayPossible\PaymentGateway\Helper\Data $helper,
        \Magento\Sales\Model\OrderFactory $orderFactory,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Magento\Framework\Json\Helper\Data $jsonHelper,
        \Magento\Framework\Event\Manager $eventManager,
        \Magento\Framework\UrlInterface $urlBuilder,
        \Psr\Log\LoggerInterface $logger,
        Client $client,
        CartBuilder $cartBuilder,
        CartRepositoryInterface $quoteRepository,
        FormKeyValidator $formKeyValidator
    ) {
        $this->_jsonResultFactory = $jsonResultFactory;
        $this->checkoutSession = $checkoutSession;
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
        $this->formKeyValidator = $formKeyValidator;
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

        $refusal = $this->getRefusalReason($quote);
        if ($refusal !== null) {
            $this->logger->warning(sprintf(
                'PayPossible application not started for quote %s: %s',
                $quote->getId(),
                $refusal
            ));
            return $resultJson->setHttpResponseCode(400)->setData(['error' => self::ERROR_MESSAGE]);
        }

        $email = $this->getValidEmail($params['email'] ?? '');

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
     * Why this request must not start an application, or null when it may.
     *
     * The form key is checked here too: Magento's CSRF check skips AJAX requests, which is how checkout calls this.
     *
     * @param Quote $quote
     * @return string|null
     */
    private function getRefusalReason(Quote $quote): ?string
    {
        if (!$this->formKeyValidator->validate($this->getRequest())) {
            return 'invalid form key';
        }
        if (!$this->helper->getIsActive()) {
            return 'PayPossible is disabled';
        }
        if (!$quote->getIsActive() || !(int) $quote->getItemsCount()) {
            return 'the quote is not active or has no items';
        }
        $method = $quote->getPayment()->getMethod();
        if ($method !== PaymentMethod::METHOD_CODE) {
            return sprintf('the quote\'s payment method is "%s", not PayPossible', (string) $method);
        }
        return null;
    }

    /**
     * Create the cart and lead, and bind the lead to the quote.
     *
     * @param Quote $quote
     * @param string|null $email
     * @return array<string,mixed> The created lead, with a non-empty id and app_url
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
     * @return array<string,mixed>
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
