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

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect as RedirectResult;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use PayPossible\PaymentGateway\Model\OrderRecovery;
use Psr\Log\LoggerInterface;

/**
 * Where PayPossible sends the shopper's browser back to (the lead's redirect_url).
 *
 * The order is placed server-side, by the webhook or by OrderRecovery, so the checkout session doesn't know about it,
 * and Magento's success page would send the shopper to the cart. This finds the order placed from the session's quote,
 * recovering it first if the webhook hasn't placed it, and puts it in the session so the success page shows it.
 */
class Redirect extends Action implements CsrfAwareActionInterface
{
    /**
     * @var string[]
     */
    protected $_publicActions = ['redirect'];

    /**
     * @var ManagerInterface
     */
    protected $_messageManager;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var CartRepositoryInterface
     */
    private $quoteRepository;

    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @var SearchCriteriaBuilder
     */
    private $searchCriteriaBuilder;

    /**
     * @var OrderRecovery
     */
    private $orderRecovery;

    /**
     * @param Context $context
     * @param ManagerInterface $messageManager
     * @param LoggerInterface $logger
     * @param CheckoutSession $checkoutSession
     * @param CartRepositoryInterface $quoteRepository
     * @param OrderRepositoryInterface $orderRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param OrderRecovery $orderRecovery
     */
    public function __construct(
        Context $context,
        ManagerInterface $messageManager,
        LoggerInterface $logger,
        CheckoutSession $checkoutSession,
        CartRepositoryInterface $quoteRepository,
        OrderRepositoryInterface $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        OrderRecovery $orderRecovery
    ) {
        parent::__construct($context);
        $this->_messageManager = $messageManager;
        $this->logger = $logger;
        $this->checkoutSession = $checkoutSession;
        $this->quoteRepository = $quoteRepository;
        $this->orderRepository = $orderRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->orderRecovery = $orderRecovery;
    }

    /**
     * Get csrf validation exception
     *
     * @param RequestInterface $request
     * @return InvalidRequestException|null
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
     * Show the order placed from the checkout quote, or send the shopper to the cart if there's none yet.
     *
     * @return RedirectResult
     */
    public function execute()
    {
        $result = $this->resultRedirectFactory->create();

        $quote = $this->getSessionQuote();
        if ($quote === null || !$quote->getData('paypossible_lead_id')) {
            return $result->setPath('checkout/cart');
        }

        $order = $this->findOrderForQuote((int) $quote->getId());
        if ($order === null && $quote->getIsActive()) {
            // The webhook hasn't placed it (yet, or its order lookup failed): ask PayPossible now.
            $this->orderRecovery->recover($quote);
            $order = $this->findOrderForQuote((int) $quote->getId());
        }

        if ($order === null) {
            $this->_messageManager->addNoticeMessage(__(
                'Your PayPossible application is still being processed. If it\'s approved, your order will be placed '
                . 'automatically and you\'ll receive a confirmation email.'
            ));
            return $result->setPath('checkout/cart');
        }

        // What Magento's success page checks for, and the order it shows.
        $this->checkoutSession->setLastQuoteId($quote->getId());
        $this->checkoutSession->setLastSuccessQuoteId($quote->getId());
        $this->checkoutSession->setLastOrderId($order->getEntityId());
        $this->checkoutSession->setLastRealOrderId($order->getIncrementId());
        $this->checkoutSession->setLastOrderStatus($order->getStatus());
        return $result->setPath('checkout/onepage/success');
    }

    /**
     * The checkout session's quote, active or not: once its order is placed, the quote is inactive.
     *
     * @return Quote|null
     */
    private function getSessionQuote(): ?Quote
    {
        $quoteId = (int) $this->checkoutSession->getQuoteId();
        if (!$quoteId) {
            return null;
        }
        try {
            $quote = $this->quoteRepository->get($quoteId);
        } catch (NoSuchEntityException $e) {
            return null;
        }
        return $quote instanceof Quote ? $quote : null;
    }

    /**
     * The PayPossible order placed from a quote, if any.
     *
     * @param int $quoteId
     * @return OrderInterface|null
     */
    private function findOrderForQuote(int $quoteId): ?OrderInterface
    {
        $criteria = $this->searchCriteriaBuilder
            ->addFilter('quote_id', $quoteId)
            ->addFilter('paypossible_order_id', true, 'notnull')
            ->create();
        $orders = $this->orderRepository->getList($criteria)->getItems();
        return $orders ? reset($orders) : null;
    }
}
