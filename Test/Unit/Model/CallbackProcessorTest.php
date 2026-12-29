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
use PayPossible\PaymentGateway\Helper\Data;
use Psr\Log\LoggerInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\CallbackProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CallbackProcessorTest extends TestCase
{
    private const ORDER_ID = '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b';
    private const LEAD_ID = '0f1e2d3c-4b5a-4968-8776-655443322110';
    private const MERCHANT_ID = 'merchant-1';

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
     * @var CallbackProcessor
     */
    private $processor;

    protected function setUp(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->quoteManagement = $this->createMock(QuoteManagement::class);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturnCallback(fn () => $this->lockAvailable);

        $searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        $quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $quoteRepository->method('getList')->willReturnCallback(function () {
            $results = $this->createMock(CartSearchResultsInterface::class);
            $results->method('getItems')->willReturn($this->quotesForLead);
            return $results;
        });

        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->orderRepository->method('getList')->willReturnCallback(function () {
            $results = $this->createMock(OrderSearchResultInterface::class);
            $results->method('getTotalCount')->willReturn($this->existingOrderCount);
            return $results;
        });

        $helper = $this->createMock(Data::class);
        $helper->method('getConfigValue')->willReturnMap([['merchant_id', self::MERCHANT_ID]]);

        $this->processor = new CallbackProcessor(
            $this->client,
            $quoteRepository,
            $this->orderRepository,
            $searchCriteriaBuilder,
            $this->quoteManagement,
            $this->lockManager,
            $helper,
            $this->createMock(LoggerInterface::class)
        );
    }

    public function testApprovedOrderForBoundQuotePlacesOrderWithApiOrderId(): void
    {
        $quote = $this->givenQuote('95.79');
        $this->givenApiOrder();
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $this->quoteManagement->expects($this->once())->method('submit')->with($quote)->willReturn($order);
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $result = $this->processor->process(['type' => 'order', 'id' => self::ORDER_ID, 'status' => 'approved']);

        $this->assertSame(CallbackProcessor::RESULT_PLACED, $result);
        $this->assertSame(self::ORDER_ID, $order->getData('paypossible_order_id'));
    }

    public function testGuestQuoteIsSubmittedAsGuestWithPayPossiblePayment(): void
    {
        $quote = $this->givenQuote('95.79');
        $this->givenApiOrder();
        $this->quoteManagement->method('submit')
            ->willReturn($this->getMockBuilder(Order::class)->disableOriginalConstructor()->onlyMethods([])->getMock());

        $this->processor->process(['type' => 'order', 'id' => self::ORDER_ID]);

        $this->assertTrue($quote->getCustomerIsGuest());
        $this->assertSame('shopper@example.test', $quote->getCustomerEmail());
        $this->assertSame('paypossible', $quote->getPayment()->getMethod());
    }

    public function testReportedForgedCallbackPlacesNoOrder(): void
    {
        $this->givenQuote('95.79');
        $this->client->expects($this->never())->method('getOrder');
        $this->quoteManagement->expects($this->never())->method('submit');

        $result = $this->processor->process(['reference_id' => 42, 'order_id' => 'FAKE-ORDER-1']);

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
        $this->client->expects($this->never())->method('getOrder');
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(CallbackProcessor::RESULT_IGNORED, $this->processor->process($payload));
    }

    public function testUnsafeOrderIdIsRejected(): void
    {
        $this->client->method('getOrder')->willThrowException(new \InvalidArgumentException('unsafe'));
        $this->quoteManagement->expects($this->never())->method('submit');

        $this->assertSame(
            CallbackProcessor::RESULT_REJECTED,
            $this->processor->process(['type' => 'order', 'id' => '../merchants'])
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

    public function testWebhookStatusIsNotTrusted(): void
    {
        $this->givenQuote('95.79');
        $this->givenApiOrder(['status' => 'pending']);
        $this->quoteManagement->expects($this->never())->method('submit');

        $result = $this->processor->process(['type' => 'order', 'id' => self::ORDER_ID, 'status' => 'approved']);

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
        $this->givenApiOrder(['merchant' => ['id' => 'someone-else']]);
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
        $this->quoteManagement->method('submit')->willThrowException(new \RuntimeException('Out of stock'));
        $this->lockManager->expects($this->once())->method('unlock');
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
        return $this->processor->process(['type' => 'order', 'id' => self::ORDER_ID, 'status' => 'approved']);
    }

    /**
     * The API returns an approved order for this merchant and LEAD_ID, with any field overridden.
     *
     * @param array $overrides
     * @return void
     */
    private function givenApiOrder(array $overrides = []): void
    {
        $this->client->method('getOrder')->with(self::ORDER_ID)->willReturn(array_merge([
            'id' => self::ORDER_ID,
            'status' => 'approved',
            'merchant' => ['id' => self::MERCHANT_ID],
            'lead' => ['id' => self::LEAD_ID],
            'total' => '95.79',
        ], $overrides));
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
        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $billing = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods([])->getMock();

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'collectTotals', 'getPayment', 'getBillingAddress'])
            ->getMock();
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
