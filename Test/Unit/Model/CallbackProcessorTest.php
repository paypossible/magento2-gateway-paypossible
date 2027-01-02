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

use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartSearchResultsInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Payment;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\CallbackProcessor;
use PayPossible\PaymentGateway\Model\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class CallbackProcessorTest extends TestCase
{
    use TestDoubleTrait;

    private const ORDER_ID = '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b';
    private const LEAD_ID = '0f1e2d3c-4b5a-4968-8776-655443322110';
    /**
     * The Merchant ID setting holds the merchant's code, as in merchants/<code>/; the API's merchant.id is a UUID.
     */
    private const MERCHANT_ID = 'merchant-1';
    private const MERCHANT_UUID = '3c0dfda3-0000-4440-81a1-76803a6ad8a2';

    /**
     * @var Client|MockObject
     */
    private $client;

    /**
     * @var QuoteManagement|MockObject
     */
    private $quoteManagement;

    /**
     * @var OrderRepositoryInterface|MockObject
     */
    private $orderRepository;

    /**
     * @var LockManagerInterface|MockObject
     */
    private $lockManager;

    /**
     * @var Quote[] Quotes bound to LEAD_ID.
     */
    private $quotesForLead = [];

    /**
     * @var bool Whether the per-order lock can be taken.
     */
    private $lockAvailable = true;

    /**
     * @var int Existing Magento orders already carrying ORDER_ID.
     */
    private $existingOrderCount = 0;

    /**
     * @var CartRepositoryInterface
     */
    private $quoteRepository;

    /**
     * @var SearchCriteriaBuilder
     */
    private $searchCriteriaBuilder;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * @var array<int,int|null> The store id of each getOrder() call.
     */
    private $lookupStores = [];

    /**
     * @var CallbackProcessor|null Built on first use, from the doubles the test has chosen.
     */
    private $processor;

    protected function setUp(): void
    {
        // Every test sets an expectation on submit(), so this one is a mock; the rest are stubs unless a test
        // swaps in a mock via the useMock*() helpers before the processor is built.
        $this->quoteManagement = $this->createMock(QuoteManagement::class);
        $this->client = $this->createStub(Client::class);
        $this->lockManager = $this->stubLockManager($this->createStub(LockManagerInterface::class));
        $this->orderRepository = $this->stubOrderRepository($this->createStub(OrderRepositoryInterface::class));

        $this->searchCriteriaBuilder = $this->createStub(SearchCriteriaBuilder::class);
        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($this->createStub(SearchCriteria::class));

        $this->quoteRepository = $this->createStub(CartRepositoryInterface::class);
        $this->quoteRepository->method('getList')->willReturnCallback(function () {
            $results = $this->createStub(CartSearchResultsInterface::class);
            $results->method('getItems')->willReturn($this->quotesForLead);
            return $results;
        });

        // The current store is MERCHANT_ID; store 2, another website, is another PayPossible merchant.
        $this->config = $this->createStub(Config::class);
        $this->config->method('getMerchantId')->willReturnMap([[null, self::MERCHANT_ID], [2, 'merchant-2']]);
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    /**
     * The processor under test, built once from the current doubles.
     *
     * @return CallbackProcessor
     */
    private function processor(): CallbackProcessor
    {
        return $this->processor ??= new CallbackProcessor(
            $this->client,
            $this->quoteRepository,
            $this->orderRepository,
            $this->searchCriteriaBuilder,
            $this->quoteManagement,
            $this->lockManager,
            $this->config,
            $this->logger
        );
    }

    /**
     * Replace the client stub with a mock, for a test that sets expectations on it.
     *
     * @return Client|MockObject
     */
    private function useMockClient(): Client
    {
        return $this->client = $this->createMock(Client::class);
    }

    /**
     * Replace the order repository stub with a mock that keeps its getList() behaviour.
     *
     * @return OrderRepositoryInterface|MockObject
     */
    private function useMockOrderRepository(): OrderRepositoryInterface
    {
        return $this->orderRepository = $this->stubOrderRepository($this->createMock(OrderRepositoryInterface::class));
    }

    /**
     * Replace the lock manager stub with a mock that keeps its lock() behaviour.
     *
     * @return LockManagerInterface|MockObject
     */
    private function useMockLockManager(): LockManagerInterface
    {
        return $this->lockManager = $this->stubLockManager($this->createMock(LockManagerInterface::class));
    }

    /**
     * Make getList() report $existingOrderCount Magento orders carrying ORDER_ID.
     *
     * @param OrderRepositoryInterface $orderRepository
     * @return OrderRepositoryInterface
     */
    private function stubOrderRepository(OrderRepositoryInterface $orderRepository): OrderRepositoryInterface
    {
        $orderRepository->method('getList')->willReturnCallback(function () {
            $results = $this->createStub(OrderSearchResultInterface::class);
            $results->method('getTotalCount')->willReturn($this->existingOrderCount);
            return $results;
        });
        return $orderRepository;
    }

    /**
     * Make lock() succeed unless $lockAvailable is false.
     *
     * @param LockManagerInterface $lockManager
     * @return LockManagerInterface
     */
    private function stubLockManager(LockManagerInterface $lockManager): LockManagerInterface
    {
        $lockManager->method('lock')->willReturnCallback(fn () => $this->lockAvailable);
        return $lockManager;
    }

    public function testApprovedOrderForBoundQuotePlacesOrderWithApiOrderId(): void
    {
        $quote = $this->givenQuote('95.79');
        $this->givenApiOrder();
        $idAtSubmit = null;
        $this->quoteManagement->expects($this->once())->method('submit')->with($quote)
            ->willReturnCallback(function (Quote $quote) use (&$idAtSubmit) {
                // SetPayPossibleOrderIdOnOrder copies it onto the order before the order is saved.
                $idAtSubmit = $quote->getData('paypossible_order_id');
                return $this->partialStub(Order::class);
            });
        // Stored as the order is placed, so no second save.
        $this->useMockOrderRepository()->expects($this->never())->method('save');

        $result = $this->processor()->process(['type' => 'order', 'id' => self::ORDER_ID, 'status' => 'approved']);

        $this->assertSame(CallbackProcessor::RESULT_PLACED, $result);
        $this->assertSame(self::ORDER_ID, $idAtSubmit);
    }

    public function testOrderTheDatabaseRefusesAsADuplicateIsReportedAsDuplicate(): void
    {
        // Another delivery placed it between the check and the insert; the unique key refused this one.
        $this->givenQuote('95.79');
        $this->givenApiOrder();
        $this->quoteManagement->expects($this->once())->method('submit')->willReturnCallback(function () {
            $this->existingOrderCount = 1;
            throw new AlreadyExistsException(__('Unique constraint violation found'));
        });

        $this->assertSame(CallbackProcessor::RESULT_DUPLICATE, $this->process());
    }

    public function testOtherUniqueViolationIsRethrown(): void
    {
        $this->givenQuote('95.79');
        $this->givenApiOrder();
        $this->quoteManagement->expects($this->once())->method('submit')
            ->willThrowException(new AlreadyExistsException(__('Unique constraint violation found')));
        $this->expectException(AlreadyExistsException::class);

        $this->process();
    }

    public function testGuestQuoteIsSubmittedAsGuestWithPayPossiblePayment(): void
    {
        $quote = $this->givenQuote('95.79');
        $this->givenApiOrder();
        $this->quoteManagement->expects($this->once())->method('submit')->with($quote)
            ->willReturn($this->partialStub(Order::class));

        $this->processor()->process(['type' => 'order', 'id' => self::ORDER_ID]);

        $this->assertTrue($quote->getCustomerIsGuest());
        $this->assertSame('shopper@example.test', $quote->getCustomerEmail());
        $this->assertSame('paypossible', $quote->getPayment()->getMethod());
    }

    public function testReportedForgedCallbackPlacesNoOrder(): void
    {
        $this->givenQuote('95.79');
        $this->useMockClient()->expects($this->never())->method('getOrder');
        $this->quoteManagement->expects($this->never())->method('submit');

        $result = $this->processor()->process(['reference_id' => 42, 'order_id' => 'FAKE-ORDER-1']);

        $this->assertSame(CallbackProcessor::RESULT_IGNORED, $result);
    }

    /**
     * @return array
     */
    public static function nonOrderPayloadProvider(): array
    {
        return [
            'lead event' => [['type' => 'lead', 'id' => self::LEAD_ID, 'status' => 'approved']],
            'loan event' => [['type' => 'loan', 'id' => 'loan-1', 'status' => 'approved']],
            'order event without id' => [['type' => 'order', 'status' => 'approved']],
            'order event with non-string id' => [['type' => 'order', 'id' => ['x']]],
        ];
    }

    /**
     * @dataProvider nonOrderPayloadProvider
     */
    #[DataProvider('nonOrderPayloadProvider')]
    public function testPayloadsThatDoNotNameAnOrderAreIgnoredWithoutApiCall(array $payload): void
    {
        $this->useMockClient()->expects($this->never())->method('getOrder');
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_IGNORED, $this->processor()->process($payload));
    }

    public function testUnsafeOrderIdIsRejected(): void
    {
        $this->client->method('getOrder')->willThrowException(new \InvalidArgumentException('unsafe'));
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(
            CallbackProcessor::RESULT_REJECTED,
            $this->processor()->process(['type' => 'order', 'id' => '../merchants'])
        );
    }

    public function testOrderUnknownToApiIsRejected(): void
    {
        $this->givenQuote('95.79');
        $this->client->method('getOrder')->willThrowException(new ApiException('HTTP 404', 404, '{}'));
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $this->process());
    }

    /**
     * @return array
     */
    public static function nonApprovedStatusProvider(): array
    {
        $statuses = ['pending', 'sent', 'approving', 'shipped', 'processing', 'paid', 'paid_merchant',
            'cancelling', 'cancelled', 'refunding', 'refunded'];
        return array_combine($statuses, array_map(fn ($status) => [$status], $statuses));
    }

    /**
     * @dataProvider nonApprovedStatusProvider
     */
    #[DataProvider('nonApprovedStatusProvider')]
    public function testOrderNotApprovedIsRejected(string $status): void
    {
        $this->givenQuote('95.79');
        $this->givenApiOrder(['status' => $status]);
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $this->process());
    }

    public function testPendingApplicationIsLoggedAsInfoNotAsAWarning(): void
    {
        // Expected while the shopper is still applying; recovery asks about it every 15 minutes.
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->givenQuote('95.79');
        $this->givenApiOrder(['status' => 'pending']);
        $this->quoteManagement->expects($this->never())->method('submit');
        $this->logger->expects($this->never())->method('warning');
        $this->logger->expects($this->once())->method('info');

        $this->process();
    }

    public function testOrderOnAnotherWebsiteIsFetchedAndCheckedWithThatWebsitesMerchant(): void
    {
        $quote = $this->givenQuote('95.79');
        $this->givenApiOrder(['merchant' => ['id' => '4d1efda3-0000-4440-81a1-76803a6ad8a2', 'code' => 'merchant-2']]);
        $this->quoteManagement->expects($this->once())->method('submit')->with($quote)
            ->willReturn($this->partialStub(Order::class));

        $result = $this->processor()->processOrder(self::ORDER_ID, 2);

        $this->assertSame(CallbackProcessor::RESULT_PLACED, $result);
        $this->assertSame([2], $this->lookupStores);
    }

    public function testWebhookStatusIsNotTrusted(): void
    {
        $this->givenQuote('95.79');
        $this->givenApiOrder(['status' => 'pending']);
        $this->quoteManagement->expects($this->never())->method('submit');

        $result = $this->processor()->process(['type' => 'order', 'id' => self::ORDER_ID, 'status' => 'approved']);

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $result);
    }

    public function testApiResponseForADifferentOrderIsRejected(): void
    {
        $this->givenQuote('95.79');
        $this->givenApiOrder(['id' => '9f9f9f9f-0000-4000-8000-000000000000']);
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $this->process());
    }

    public function testOrderForAnotherMerchantIsRejected(): void
    {
        $this->givenQuote('95.79');
        $this->givenApiOrder([
            'merchant' => ['id' => '9f8e7d6c-0000-4000-8000-000000000000', 'code' => 'someone-else'],
        ]);
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $this->process());
    }

    public function testOrderIsMatchedOnTheMerchantCodeNotItsUuid(): void
    {
        // Another merchant whose UUID happens to equal our code must not pass.
        $this->givenQuote('95.79');
        $this->givenApiOrder(['merchant' => ['id' => self::MERCHANT_ID, 'code' => 'another-code']]);
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $this->process());
    }

    public function testOrderWhoseLeadIsNotBoundToAnyQuoteIsRejected(): void
    {
        $this->givenApiOrder();
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $this->process());
    }

    public function testOrderWithoutLeadIsRejected(): void
    {
        $this->givenQuote('95.79');
        $this->givenApiOrder(['lead' => null]);
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $this->process());
    }

    public function testLeadBoundToSeveralQuotesIsRejected(): void
    {
        $this->givenQuote('95.79');
        $this->givenQuote('95.79');
        $this->givenApiOrder();
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $this->process());
    }

    public function testFinancedTotalOneCentShortOfQuoteIsRejected(): void
    {
        $this->givenQuote('95.79');
        $this->givenApiOrder(['total' => '95.78']);
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $this->process());
    }

    public function testTotalIsComparedAfterRecollectingQuoteTotals(): void
    {
        // E.g. the shopper added an item after applying: the stored total is stale, the recollected one isn't.
        $this->givenQuote('95.79', '150.00');
        $this->givenApiOrder(['total' => '95.79']);
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $this->process());
    }

    public function testOrderAlreadyPlacedIsReportedAsDuplicate(): void
    {
        $this->givenQuote('95.79');
        $this->givenApiOrder();
        $this->existingOrderCount = 1;
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_DUPLICATE, $this->process());
    }

    public function testInactiveQuoteIsReportedAsDuplicate(): void
    {
        $this->givenQuote('95.79')->setIsActive(false);
        $this->givenApiOrder();
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_DUPLICATE, $this->process());
    }

    public function testConcurrentDeliveryThatCannotTakeLockPlacesNoOrder(): void
    {
        $this->lockAvailable = false;
        $this->givenQuote('95.79');
        $this->givenApiOrder();
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_DUPLICATE, $this->process());
    }

    public function testLockIsReleasedWhenSubmitFails(): void
    {
        $this->givenQuote('95.79');
        $this->givenApiOrder();
        $this->quoteManagement->expects($this->once())->method('submit')
            ->willThrowException(new \RuntimeException('Out of stock'));
        $this->useMockLockManager()->expects($this->once())->method('unlock');
        $this->expectException(\RuntimeException::class);

        $this->process();
    }

    /**
     * Process an order callback for ORDER_ID.
     *
     * @return string
     */
    private function process(): string
    {
        return $this->processor()->process(['type' => 'order', 'id' => self::ORDER_ID, 'status' => 'approved']);
    }

    /**
     * The API returns an approved order for this merchant and LEAD_ID, with any field overridden.
     *
     * @param array $overrides
     * @return void
     */
    private function givenApiOrder(array $overrides = []): void
    {
        $order = array_merge([
            'id' => self::ORDER_ID,
            'status' => 'approved',
            'merchant' => ['id' => self::MERCHANT_UUID, 'code' => self::MERCHANT_ID],
            'lead' => ['id' => self::LEAD_ID],
            'total' => '95.79',
        ], $overrides);
        // A stub can't use with(); check the requested id here instead.
        $this->client->method('getOrder')->willReturnCallback(function (string $id, ?int $storeId = null) use ($order) {
            $this->lookupStores[] = $storeId;
            if ($id !== self::ORDER_ID) {
                throw new \UnexpectedValueException("Unexpected getOrder('$id')");
            }
            return $order;
        });
    }

    /**
     * Bind an active guest quote to LEAD_ID.
     *
     * @param string $storedGrandTotal Base grand total as stored on the quote
     * @param string|null $recollectedGrandTotal Base grand total after collectTotals(), if it differs
     * @return Quote
     */
    private function givenQuote(string $storedGrandTotal, ?string $recollectedGrandTotal = null): Quote
    {
        $payment = $this->partialStub(Payment::class);
        $billing = $this->partialStub(Address::class);

        $quote = $this->partialStub(Quote::class, ['getId', 'collectTotals', 'getPayment', 'getBillingAddress']);
        $quote->method('getId')->willReturn(42);
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getBillingAddress')->willReturn($billing);
        $quote->method('collectTotals')->willReturnCallback(function () use ($quote, $recollectedGrandTotal) {
            if ($recollectedGrandTotal !== null) {
                $quote->setData('base_grand_total', $recollectedGrandTotal);
            }
            return $quote;
        });
        $quote->setData([
            'is_active' => true,
            'paypossible_lead_id' => self::LEAD_ID,
            'customer_email' => 'shopper@example.test',
            'base_grand_total' => $storedGrandTotal,
        ]);

        $this->quotesForLead[] = $quote;
        return $quote;
    }
}
