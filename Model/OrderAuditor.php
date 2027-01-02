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

use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Model\Order;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\Api\OrderMerchant;

/**
 * Re-checks Magento orders carrying a PayPossible order id against the PayPossible API.
 *
 * Before the success callback verified orders, anyone could place one with an arbitrary PayPossible order id.
 * This finds orders whose id PayPossible doesn't know, or whose PayPossible order was never approved, is for
 * another merchant, lead or amount, or is shared with another Magento order. It only reads.
 */
class OrderAuditor
{
    public const INVALID_ID = 'invalid_id';
    public const UNKNOWN_TO_PAYPOSSIBLE = 'unknown_to_paypossible';
    public const LOOKUP_FAILED = 'lookup_failed';
    public const NOT_APPROVED = 'not_approved';
    public const CANCELLED = 'cancelled';
    public const OTHER_MERCHANT = 'other_merchant';
    public const TOTAL_MISMATCH = 'total_mismatch';
    public const LEAD_MISMATCH = 'lead_mismatch';
    public const DUPLICATE_ID = 'duplicate_id';

    /**
     * PayPossible statuses an order can only reach by being approved first.
     */
    private const APPROVED_OR_LATER = [
        'approved',
        'shipped',
        'processing',
        'paid',
        'paid_merchant',
        'refunding',
        'refunded',
    ];

    /**
     * Statuses after cancellation, which may or may not have followed approval.
     */
    private const CANCELLED_STATUSES = ['cancelling', 'cancelled'];

    /**
     * @var Client
     */
    private $client;

    /**
     * @var CartRepositoryInterface
     */
    private $quoteRepository;

    /**
     * @var Config
     */
    private $config;

    /**
     * [API order or null, problems] for each store and PayPossible order id, so each is fetched once with the
     * credentials of the order's website.
     *
     * @var array<string,array{0:array<string,mixed>|null,1:array<string,string>}>
     */
    private $fetched = [];

    /**
     * @param Client $client
     * @param CartRepositoryInterface $quoteRepository
     * @param Config $config
     */
    public function __construct(Client $client, CartRepositoryInterface $quoteRepository, Config $config)
    {
        $this->client = $client;
        $this->quoteRepository = $quoteRepository;
        $this->config = $config;
    }

    /**
     * Audit orders.
     *
     * @param iterable|Order[] $orders Orders with a PayPossible order id
     * @return array<int,array<string,mixed>> One entry per flagged order: ['order' => increment id,
     *         'paypossible_order_id' => id, 'status' => PayPossible status or null,
     *         'problems' => [problem code => description]]
     */
    public function audit(iterable $orders): array
    {
        $this->fetched = [];
        $orders = is_array($orders) ? $orders : iterator_to_array($orders, false);
        $idCounts = array_count_values(array_map(
            fn (Order $order) => (string) $order->getData('paypossible_order_id'),
            $orders
        ));

        $findings = [];
        foreach ($orders as $order) {
            $payPossibleOrderId = (string) $order->getData('paypossible_order_id');
            [$status, $problems] = $this->checkAgainstApi($order, $payPossibleOrderId);
            if ($idCounts[$payPossibleOrderId] > 1) {
                $problems[self::DUPLICATE_ID] = sprintf(
                    'PayPossible order id is on %d Magento orders',
                    $idCounts[$payPossibleOrderId]
                );
            }
            if ($problems) {
                $findings[] = [
                    'order' => (string) $order->getIncrementId(),
                    'paypossible_order_id' => $payPossibleOrderId,
                    'status' => $status,
                    'problems' => $problems,
                ];
            }
        }
        return $findings;
    }

    /**
     * Compare one Magento order with PayPossible's record of its order.
     *
     * @param Order $order
     * @param string $payPossibleOrderId
     * @return array{0:mixed,1:array<string,string>} [PayPossible status or null, [problem code => description]]
     */
    private function checkAgainstApi(Order $order, string $payPossibleOrderId): array
    {
        // Each website may be a different PayPossible merchant, with its own token.
        $storeId = Config::storeIdOf($order);
        [$apiOrder, $fetchProblems] = $this->fetch($payPossibleOrderId, $storeId);
        if ($apiOrder === null) {
            return [null, $fetchProblems];
        }

        $status = $apiOrder['status'] ?? null;
        $problems = [];
        if (in_array($status, self::CANCELLED_STATUSES, true)) {
            $problems[self::CANCELLED] = sprintf('PayPossible order is %s', $status);
        } elseif (!in_array($status, self::APPROVED_OR_LATER, true)) {
            $problems[self::NOT_APPROVED] = sprintf('PayPossible order was never approved (status "%s")', $status);
        }
        if (!(new OrderMerchant($apiOrder))->is($this->config->getMerchantId($storeId))) {
            $problems[self::OTHER_MERCHANT] = 'PayPossible order belongs to another merchant';
        }
        if ($this->toCents($apiOrder['total'] ?? null) !== $this->toCents($order->getBaseGrandTotal())) {
            $problems[self::TOTAL_MISMATCH] = sprintf(
                'PayPossible financed %s, Magento order total is %s',
                $apiOrder['total'] ?? 'nothing',
                $order->getBaseGrandTotal()
            );
        }
        $boundLeadId = $this->getBoundLeadId($order);
        if ($boundLeadId !== null && $this->getNestedId($apiOrder, 'lead') !== $boundLeadId) {
            $problems[self::LEAD_MISMATCH] = sprintf(
                'PayPossible order is for lead %s, the quote was bound to lead %s',
                $this->getNestedId($apiOrder, 'lead'),
                $boundLeadId
            );
        }
        return [$status, $problems];
    }

    /**
     * Fetch a PayPossible order once per audit.
     *
     * @param string $payPossibleOrderId
     * @param int|null $storeId The order's store, whose credentials to fetch with
     * @return array{0:array<string,mixed>|null,1:array<string,string>} [API order or null,
     *         [problem code => description] when it couldn't be fetched]
     */
    private function fetch(string $payPossibleOrderId, ?int $storeId): array
    {
        $key = $storeId . '|' . $payPossibleOrderId;
        if (!array_key_exists($key, $this->fetched)) {
            try {
                $this->fetched[$key] = [$this->client->getOrder($payPossibleOrderId, $storeId), []];
            } catch (\InvalidArgumentException $e) {
                $this->fetched[$key] = [
                    null,
                    [self::INVALID_ID => 'Stored id is not a valid PayPossible order id'],
                ];
            } catch (ApiException $e) {
                $this->fetched[$key] = [
                    null,
                    $e->getHttpStatus() === 404
                        ? [self::UNKNOWN_TO_PAYPOSSIBLE => 'PayPossible has no such order for this merchant']
                        : [self::LOOKUP_FAILED => 'Could not fetch the order: ' . $e->getMessage()],
                ];
            }
        }
        return $this->fetched[$key];
    }

    /**
     * Get the lead GetCart bound to the order's quote, when there is one.
     *
     * @param Order $order
     * @return string|null
     */
    private function getBoundLeadId(Order $order): ?string
    {
        if (!$order->getQuoteId()) {
            return null;
        }
        try {
            $quote = $this->quoteRepository->get($order->getQuoteId());
            $leadId = $quote instanceof DataObject ? $quote->getData('paypossible_lead_id') : null;
        } catch (NoSuchEntityException $e) {
            return null;
        }
        return $leadId ? (string) $leadId : null;
    }

    /**
     * Read $apiOrder[$key]['id'] as a string, or '' when absent.
     *
     * @param array<string,mixed> $apiOrder
     * @param string $key
     * @return string
     */
    private function getNestedId(array $apiOrder, string $key): string
    {
        $value = $apiOrder[$key] ?? null;
        return is_array($value) && is_scalar($value['id'] ?? null) ? (string) $value['id'] : '';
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
