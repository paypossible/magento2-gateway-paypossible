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
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Psr\Log\LoggerInterface;
use PayPossible\PaymentGateway\Model\CallbackProcessor;

/**
 * Receives PayPossible's statusChanged webhook (the lead's callback_url).
 *
 * The webhook is unsigned and comes from PayPossible's servers, not the shopper's browser, so it is exempt from
 * CSRF validation. It is authenticated instead by CallbackProcessor, which acts only on what the PayPossible API
 * returns for the order it names.
 */
class Success extends Action implements CsrfAwareActionInterface
{
    /**
     * @var string[]
     */
    protected $_publicActions = ['success'];

    /**
     * @var JsonFactory
     */
    private $jsonResultFactory;

    /**
     * @var CallbackProcessor
     */
    private $callbackProcessor;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param Context $context
     * @param JsonFactory $jsonResultFactory
     * @param CallbackProcessor $callbackProcessor
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        JsonFactory $jsonResultFactory,
        CallbackProcessor $callbackProcessor,
        LoggerInterface $logger
    ) {
        $this->jsonResultFactory = $jsonResultFactory;
        $this->callbackProcessor = $callbackProcessor;
        $this->logger = $logger;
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
     * Handle a statusChanged webhook.
     *
     * Every well-formed webhook gets the same acknowledgement, so the response never reveals why an order was or
     * wasn't placed; the reason is logged instead.
     */
    public function execute()
    {
        $result = $this->jsonResultFactory->create();

        $request = $this->getRequest();
        $body = $request instanceof HttpRequest ? (string) $request->getContent() : '';
        $payload = json_decode($body, true);
        // A JSON object decodes to an associative array; reject scalars and JSON lists.
        if (!is_array($payload) || ($payload !== [] && array_keys($payload) === range(0, count($payload) - 1))) {
            return $result->setHttpResponseCode(400)->setData(['received' => false]);
        }

        try {
            $this->callbackProcessor->process($payload);
        } catch (\Exception $e) {
            $this->logger->error(sprintf(
                'PayPossible callback failed: %s. Payload: %s',
                $e->getMessage(),
                json_encode($payload)
            ));
            return $result->setHttpResponseCode(500)->setData(['received' => false]);
        }

        return $result->setData(['received' => true]);
    }
}
