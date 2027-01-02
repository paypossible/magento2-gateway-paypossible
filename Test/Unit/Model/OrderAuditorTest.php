<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Model;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\Config;
use PayPossible\PaymentGateway\Model\OrderAuditor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class OrderAuditorTest extends TestCase
{
    use TestDoubleTrait;

    private const PP_ORDER_ID = '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b';
    private const LEAD_ID = '0f1e2d3c-4b5a-4968-8776-655443322110';

    /**
     * @var Client|MockObject
     */
    private $client;

    /**
     * @var array<string, array|\Throwable> API responses by PayPossible order id
     */
    private $apiOrders = [];

    /**
     * @var array<int, string|null> Lead id bound to each quote id; missing quotes throw NoSuchEntityException
     */
    private $quoteLeads = [];

    /**
     * @var array<int, array{string, int|null}> [PayPossible order id, store id] of each getOrder() call
     */
    private $lookups = [];

    /**
     * @var callable Builds the subject from the doubles the test has chosen.
     */
    private $makeAuditor;

    /**
     * @var OrderAuditor|null
     */
    private $auditor;

    protected function setUp(): void
    {
        $this->client = $this->stubClient($this->createStub(Client::class));

        $quoteRepository = $this->createStub(CartRepositoryInterface::class);
        $quoteRepository->method('get')->willReturnCallback(function ($quoteId) {
            if (!array_key_exists($quoteId, $this->quoteLeads)) {
                throw new NoSuchEntityException(__('No such quote'));
            }
            $quote = $this->partialStub(Quote::class);
            $quote->setData('paypossible_lead_id', $this->quoteLeads[$quoteId]);
            return $quote;
        });

        // Store 1 (the default website) and store 2 (another website) belong to different PayPossible merchants.
        $config = $this->createStub(Config::class);
        $config->method('getMerchantId')->willReturnMap([[null, 'merchant-1'], [1, 'merchant-1'], [2, 'merchant-2']]);

        $this->makeAuditor = fn (): OrderAuditor => new OrderAuditor($this->client, $quoteRepository, $config);
    }

    /**
     * The subject under test, built once from the current doubles.
     *
     * @return OrderAuditor
     */
    private function auditor(): OrderAuditor
    {
        return $this->auditor ??= ($this->makeAuditor)();
    }

    /**
     * Answer getOrder() from $apiOrders, rejecting unsafe ids as the real client does.
     *
     * @param Client $client
     * @return Client
     */
    private function stubClient(Client $client): Client
    {
        $client->method('getOrder')->willReturnCallback(function (string $id, ?int $storeId = null) {
            $this->lookups[] = [$id, $storeId];
            if (!preg_match('/^[A-Za-z0-9-]{1,64}$/', $id)) {
                // As the real client does before any request.
                throw new \InvalidArgumentException('unsafe id');
            }
            $response = $this->apiOrders[$id] ?? new ApiException('HTTP 404', 404, '{}');
            if ($response instanceof \Throwable) {
                throw $response;
            }
            return $response;
        });
        return $client;
    }

    public function testOrderOnAnotherWebsiteIsCheckedWithThatWebsitesMerchant(): void
    {
        $this->givenApiOrder(self::PP_ORDER_ID, [
            'merchant' => ['id' => '4d1efda3-0000-4440-81a1-76803a6ad8a2', 'code' => 'merchant-2'],
        ]);

        $findings = $this->auditor()->audit([$this->createOrder('000000002', self::PP_ORDER_ID, null, 2)]);

        $this->assertSame([], $findings);
        $this->assertSame([[self::PP_ORDER_ID, 2]], $this->lookups);
    }

    public function testSameIdOnTwoWebsitesIsFetchedWithEachWebsitesCredentials(): void
    {
        $this->givenApiOrder(self::PP_ORDER_ID);

        $this->auditor()->audit([
            $this->createOrder('000000001', self::PP_ORDER_ID, null, 1),
            $this->createOrder('000000002', self::PP_ORDER_ID, null, 2),
        ]);

        $this->assertSame([[self::PP_ORDER_ID, 1], [self::PP_ORDER_ID, 2]], $this->lookups);
    }

    public function testGenuineOrderIsNotFlagged(): void
    {
        $this->givenApiOrder(self::PP_ORDER_ID);
        $this->quoteLeads[5] = self::LEAD_ID;

        $this->assertSame([], $this->auditor()->audit([$this->createOrder('000000001', self::PP_ORDER_ID, 5)]));
    }

    /**
     * @return array
     */
    public static function laterStatusProvider(): array
    {
        return [['shipped'], ['processing'], ['paid'], ['paid_merchant'], ['refunding'], ['refunded']];
    }

    /**
     * @dataProvider laterStatusProvider
     */
    #[DataProvider('laterStatusProvider')]
    public function testOrderApprovedAndThenProgressedIsNotFlagged(string $status): void
    {
        $this->givenApiOrder(self::PP_ORDER_ID, ['status' => $status]);

        $this->assertSame([], $this->auditor()->audit([$this->createOrder('000000001', self::PP_ORDER_ID)]));
    }

    public function testOrderWithoutQuoteStillChecksEverythingElse(): void
    {
        // Orders placed before Stage 2 have no bound lead; their quotes may also have been purged.
        $this->givenApiOrder(self::PP_ORDER_ID);

        $this->assertSame([], $this->auditor()->audit([$this->createOrder('000000001', self::PP_ORDER_ID, 99)]));
    }

    /**
     * @return array
     */
    public static function problemProvider(): array
    {
        return [
            'forged id unknown to PayPossible' => ['FAKE-ORDER-1', null, OrderAuditor::UNKNOWN_TO_PAYPOSSIBLE],
            'id that could alter the API path' => ['x/../../merchants/1', null, OrderAuditor::INVALID_ID],
            'never approved' => [self::PP_ORDER_ID, ['status' => 'sent'], OrderAuditor::NOT_APPROVED],
            'cancelled at PayPossible' => [self::PP_ORDER_ID, ['status' => 'cancelled'], OrderAuditor::CANCELLED],
            'another merchant' => [
                self::PP_ORDER_ID,
                ['merchant' => ['id' => '9f8e7d6c-0000-4000-8000-000000000000', 'code' => 'other']],
                OrderAuditor::OTHER_MERCHANT,
            ],
            'financed a different amount' => [self::PP_ORDER_ID, ['total' => '10.00'], OrderAuditor::TOTAL_MISMATCH],
            'financed another lead' => [
                self::PP_ORDER_ID,
                ['lead' => ['id' => 'other-lead']],
                OrderAuditor::LEAD_MISMATCH,
            ],
        ];
    }

    /**
     * @dataProvider problemProvider
     */
    #[DataProvider('problemProvider')]
    public function testSuspiciousOrderIsFlagged(string $storedId, ?array $apiOverrides, string $expectedProblem): void
    {
        if ($apiOverrides !== null) {
            $this->givenApiOrder($storedId, $apiOverrides);
        }
        $this->quoteLeads[5] = self::LEAD_ID;

        $findings = $this->auditor()->audit([$this->createOrder('000000001', $storedId, 5)]);

        $this->assertCount(1, $findings);
        $this->assertSame('000000001', $findings[0]['order']);
        $this->assertSame($storedId, $findings[0]['paypossible_order_id']);
        $this->assertArrayHasKey($expectedProblem, $findings[0]['problems']);
    }

    public function testApiOutageIsReportedSeparatelyFromForgery(): void
    {
        $this->apiOrders[self::PP_ORDER_ID] = new ApiException('HTTP 503', 503, '');

        $findings = $this->auditor()->audit([$this->createOrder('000000001', self::PP_ORDER_ID)]);

        $this->assertSame([OrderAuditor::LOOKUP_FAILED], array_keys($findings[0]['problems']));
    }

    public function testPayPossibleIdOnSeveralOrdersFlagsEachOfThem(): void
    {
        $this->givenApiOrder(self::PP_ORDER_ID);

        $findings = $this->auditor()->audit([
            $this->createOrder('000000001', self::PP_ORDER_ID),
            $this->createOrder('000000002', self::PP_ORDER_ID),
        ]);

        $this->assertSame(['000000001', '000000002'], array_column($findings, 'order'));
        foreach ($findings as $finding) {
            $this->assertArrayHasKey(OrderAuditor::DUPLICATE_ID, $finding['problems']);
        }
    }

    public function testEachPayPossibleOrderIsFetchedOnce(): void
    {
        $this->client = $this->stubClient($this->createMock(Client::class));
        $this->givenApiOrder(self::PP_ORDER_ID);
        $this->client->expects($this->once())->method('getOrder');

        $this->auditor()->audit([
            $this->createOrder('000000001', self::PP_ORDER_ID),
            $this->createOrder('000000002', self::PP_ORDER_ID),
        ]);
    }

    /**
     * @param string $id
     * @param array $overrides
     * @return void
     */
    private function givenApiOrder(string $id, array $overrides = []): void
    {
        $this->apiOrders[$id] = array_merge([
            'id' => $id,
            'status' => 'approved',
            // The Merchant ID setting holds the code; the API's merchant.id is a UUID.
            'merchant' => ['id' => '3c0dfda3-0000-4440-81a1-76803a6ad8a2', 'code' => 'merchant-1'],
            'lead' => ['id' => self::LEAD_ID],
            'total' => '95.79',
        ], $overrides);
    }

    /**
     * @param string $incrementId
     * @param string $payPossibleOrderId
     * @param int|null $quoteId
     * @param int|null $storeId
     * @return Order
     */
    private function createOrder(
        string $incrementId,
        string $payPossibleOrderId,
        ?int $quoteId = null,
        ?int $storeId = 1
    ): Order {
        $order = $this->partialStub(Order::class);
        $order->setData([
            'increment_id' => $incrementId,
            'paypossible_order_id' => $payPossibleOrderId,
            'base_grand_total' => '95.79',
            'quote_id' => $quoteId,
            'store_id' => $storeId,
        ]);
        return $order;
    }
}
