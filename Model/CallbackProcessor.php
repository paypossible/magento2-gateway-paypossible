<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Model;

use Magento\Customer\Model\Group;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\Api\OrderMerchant;

/**
 * Handles PayPossible's statusChanged webhook.
 *
 * The webhook is unsigned, so its body is only a prompt: the order it names is fetched from the API with the
 * merchant token, and every decision is made on that response. A Magento order is placed only when PayPossible
 * reports the order as approved, for this merchant, for the lead bound to an active quote, for that quote's total.
 */
class CallbackProcessor
{
    public const RESULT_PLACED = 'placed';
    public const RESULT_DUPLICATE = 'duplicate';
    public const RESULT_IGNORED = 'ignored';
    public const RESULT_REJECTED = 'rejected';

    /**
     * The only PayPossible order status that places a Magento order.
     */
    private const APPROVED = 'approved';

    /**
     * @var Client
     */
    private $client;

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
     * @var QuoteManagement
     */
    private $quoteManagement;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param Client $client
     * @param CartRepositoryInterface $quoteRepository
     * @param OrderRepositoryInterface $orderRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param QuoteManagement $quoteManagement
     * @param LockManagerInterface $lockManager
     * @param Config $config
     * @param LoggerInterface $logger
     */
    public function __construct(
        Client $client,
        CartRepositoryInterface $quoteRepository,
        OrderRepositoryInterface $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        QuoteManagement $quoteManagement,
        LockManagerInterface $lockManager,
        Config $config,
        LoggerInterface $logger
    ) {
        $this->client = $client;
        $this->quoteRepository = $quoteRepository;
        $this->orderRepository = $orderRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->quoteManagement = $quoteManagement;
        $this->lockManager = $lockManager;
        $this->config = $config;
        $this->logger = $logger;
    }

    /**
     * Process one webhook body.
     *
     * @param array<string,mixed> $payload Decoded webhook body: {type, id, status}
     * @return string One of the RESULT_* constants
     * @throws \Exception When placing a verified order fails (e.g. an item is out of stock)
     */
    public function process(array $payload): string
    {
        $type = $payload['type'] ?? null;
        $orderId = $payload['id'] ?? null;
        if ($type !== 'order' || !is_string($orderId) || $orderId === '') {
            // Lead and loan events need no action: an order is only placed once PayPossible has an approved order.
            $this->logger->info(sprintf('PayPossible callback ignored: %s', json_encode($payload)));
            return self::RESULT_IGNORED;
        }

        return $this->processOrder($orderId);
    }

    /**
     * Place the Magento order for a PayPossible order, if PayPossible reports it approved for a bound quote.
     *
     * Used by the webhook and by OrderRecovery, which finds orders the webhook missed.
     *
     * @param string $orderId PayPossible order id
     * @param int|null $storeId The store whose merchant the order must belong to; null for the current store, which
     *                          is right for the webhook, because it arrives on the store's own callback URL
     * @return string One of the RESULT_* constants
     * @throws \Exception When placing a verified order fails (e.g. an item is out of stock)
     */
    public function processOrder(string $orderId, ?int $storeId = null): string
    {
        try {
            $order = $this->client->getOrder($orderId, $storeId);
        } catch (\InvalidArgumentException $e) {
            return $this->reject($orderId, $e->getMessage());
        } catch (ApiException $e) {
            // PayPossible doesn't retry webhooks. OrderRecovery tries again, when the shopper returns and from cron.
            $this->logger->error(sprintf(
                'PayPossible order %s lookup failed, order not placed yet: %s %s',
                $orderId,
                $e->getMessage(),
                $e->getResponseBody()
            ));
            return self::RESULT_REJECTED;
        }

        if (($order['status'] ?? null) !== self::APPROVED && ($order['id'] ?? null) === $orderId) {
            // Not yet (or no longer) approved: expected while the shopper applies, so not a warning.
            $this->logger->info(sprintf(
                'PayPossible order %s not placed: status is "%s", not "%s"',
                $orderId,
                $order['status'] ?? '',
                self::APPROVED
            ));
            return self::RESULT_REJECTED;
        }

        $reason = $this->getOrderRejectionReason($order, $orderId, $storeId);
        if ($reason !== null) {
            return $this->reject($orderId, $reason);
        }

        $leadId = $this->getNestedId($order, 'lead');
        $quotes = $this->findQuotesForLead($leadId);
        if (count($quotes) !== 1) {
            return $this->reject($orderId, sprintf('%d quotes are bound to lead %s', count($quotes), $leadId));
        }

        return $this->placeOnce(reset($quotes), $order);
    }

    /**
     * Check what PayPossible says about the order, independent of any quote.
     *
     * @param array<string,mixed> $order API order
     * @param string $requestedId The id the webhook named
     * @param int|null $storeId The store whose merchant the order must belong to
     * @return string|null Why the order must not be placed, or null when it may be
     */
    private function getOrderRejectionReason(array $order, string $requestedId, ?int $storeId): ?string
    {
        if (($order['id'] ?? null) !== $requestedId) {
            return 'API returned a different order';
        }
        if (($order['status'] ?? null) !== self::APPROVED) {
            return sprintf('status is "%s", not "%s"', $order['status'] ?? '', self::APPROVED);
        }
        $merchantId = $this->config->getMerchantId($storeId);
        if (!(new OrderMerchant($order))->is($merchantId)) {
            return 'order belongs to another merchant';
        }
        if ($this->getNestedId($order, 'lead') === '') {
            return 'order has no lead';
        }
        return null;
    }

    /**
     * Read $order[$key]['id'] as a string, or '' when absent or not an object.
     *
     * @param array<string,mixed> $order
     * @param string $key
     * @return string
     */
    private function getNestedId(array $order, string $key): string
    {
        $value = $order[$key] ?? null;
        return is_array($value) && is_scalar($value['id'] ?? null) ? (string) $value['id'] : '';
    }

    /**
     * Find quotes bound to a lead by GetCart, active or not.
     *
     * @param string $leadId
     * @return Quote[]
     */
    private function findQuotesForLead(string $leadId): array
    {
        $criteria = $this->searchCriteriaBuilder->addFilter('paypossible_lead_id', $leadId)->create();
        // The quote repository returns Quote models; the filter narrows CartInterface to them.
        return array_values(array_filter(
            $this->quoteRepository->getList($criteria)->getItems(),
            static fn ($quote) => $quote instanceof Quote
        ));
    }

    /**
     * Place the order for the quote unless another delivery of this webhook already has, or is doing so now.
     *
     * @param Quote $quote
     * @param array<string,mixed> $order API order, already checked
     * @return string
     * @throws \Exception
     */
    private function placeOnce(Quote $quote, array $order): string
    {
        $orderId = (string) $order['id'];
        $lockName = 'paypossible_order_' . $orderId;
        if (!$this->lockManager->lock($lockName, 0)) {
            $this->logger->info(sprintf('PayPossible order %s is already being placed', $orderId));
            return self::RESULT_DUPLICATE;
        }

        try {
            if ($this->isAlreadyPlaced($orderId) || !$quote->getIsActive()) {
                $this->logger->info(sprintf('PayPossible order %s was already placed', $orderId));
                return self::RESULT_DUPLICATE;
            }
            return $this->placeVerified($quote, $order);
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    /**
     * Check whether a Magento order already carries this PayPossible order id.
     *
     * @param string $orderId
     * @return bool
     */
    private function isAlreadyPlaced(string $orderId): bool
    {
        $criteria = $this->searchCriteriaBuilder->addFilter('paypossible_order_id', $orderId)->create();
        return $this->orderRepository->getList($criteria)->getTotalCount() > 0;
    }

    /**
     * Check the financed amount against the quote, then submit it.
     *
     * @param Quote $quote
     * @param array<string,mixed> $order API order, already checked
     * @return string
     * @throws \Exception
     */
    private function placeVerified(Quote $quote, array $order): string
    {
        $orderId = (string) $order['id'];

        // Recollect so a cart changed after applying is compared at its current total, not a stale one.
        $quote->collectTotals();
        $financedCents = $this->toCents($order['total'] ?? null);
        $quoteCents = $this->toCents($quote->getBaseGrandTotal());
        if ($financedCents === null || $financedCents !== $quoteCents) {
            return $this->reject($orderId, sprintf(
                'financed total %s does not match quote %s grand total %s',
                $order['total'] ?? 'missing',
                $quote->getId(),
                $quote->getBaseGrandTotal()
            ));
        }

        if (!$quote->getCustomerId()) {
            $email = $quote->getCustomerEmail() ?: $quote->getBillingAddress()->getEmail();
            if (!$email) {
                return $this->reject($orderId, sprintf('guest quote %s has no email', $quote->getId()));
            }
            $quote->setCustomerId(null)
                ->setCustomerEmail($email)
                ->setCustomerIsGuest(true)
                ->setCustomerGroupId(Group::NOT_LOGGED_IN_ID);
        }
        $quote->getPayment()->setMethod(PaymentMethod::METHOD_CODE);
        // Not saved with the quote (it has no such column): Observer\SetPayPossibleOrderIdOnOrder copies it onto the
        // order before the order is saved, so sales_order's unique key refuses a second order for this id (#12).
        $quote->setData('paypossible_order_id', $orderId);

        try {
            $magentoOrder = $this->quoteManagement->submit($quote);
        } catch (AlreadyExistsException $e) {
            if (!$this->isAlreadyPlaced($orderId)) {
                throw $e;
            }
            $this->logger->info(sprintf('PayPossible order %s was placed by another delivery', $orderId));
            return self::RESULT_DUPLICATE;
        }

        $this->logger->info(sprintf(
            'PayPossible order %s placed as Magento order %s for quote %s',
            $orderId,
            $magentoOrder->getIncrementId(),
            $quote->getId()
        ));
        return self::RESULT_PLACED;
    }

    /**
     * Log why an order was not placed.
     *
     * @param string $orderId
     * @param string $reason
     * @return string
     */
    private function reject(string $orderId, string $reason): string
    {
        $this->logger->warning(sprintf('PayPossible order %s not placed: %s', $orderId, $reason));
        return self::RESULT_REJECTED;
    }

    /**
     * Convert a decimal amount to integer cents; null when it isn't numeric.
     *
     * @param mixed $amount
     * @return int|null
     */
    private function toCents($amount): ?int
    {
        return is_numeric($amount) ? (int) round((float) $amount * 100) : null;
    }
}
