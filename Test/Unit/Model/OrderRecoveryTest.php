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

use Magento\Quote\Model\Quote;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\CallbackProcessor;
use PayPossible\PaymentGateway\Model\OrderRecovery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class OrderRecoveryTest extends TestCase
{
    private const LEAD_ID = '0f1e2d3c-4b5a-4968-8776-655443322110';

    /**
     * @var array<string,array<string,mixed>|\Throwable> getLead() answers, by lead id
     */
    private $leads = [];

    /**
     * @var array<string,array<string,mixed>|\Throwable> getLoan() answers, by loan id
     */
    private $loans = [];

    /**
     * @var array<string,string> processOrder() answers, by PayPossible order id; missing ids are rejected
     */
    private $results = [];

    /**
     * @var array<int,string> Every API call made, as "method id store".
     */
    private $calls = [];

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * @var CallbackProcessor|MockObject
     */
    private $processor;

    protected function setUp(): void
    {
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->processor = $this->createStub(CallbackProcessor::class);
    }

    /**
     * The recovery under test, with an API and a processor answering from $leads, $loans and $results.
     *
     * @return OrderRecovery
     */
    private function recovery(): OrderRecovery
    {
        $client = $this->createStub(Client::class);
        $client->method('getLead')->willReturnCallback(fn ($id, $storeId = null) => $this->answer(
            'getLead',
            $id,
            $storeId,
            $this->leads
        ));
        $client->method('getLoan')->willReturnCallback(fn ($id, $storeId = null) => $this->answer(
            'getLoan',
            $id,
            $storeId,
            $this->loans
        ));
        $this->processor->method('processOrder')->willReturnCallback(function ($id, $storeId = null) {
            $this->calls[] = "processOrder $id $storeId";
            return $this->results[$id] ?? CallbackProcessor::RESULT_REJECTED;
        });

        return new OrderRecovery($client, $this->processor, $this->logger);
    }

    /**
     * Record an API call and answer it like the real client.
     *
     * @param string $method
     * @param string $id
     * @param int|null $storeId
     * @param array<string,array<string,mixed>|\Throwable> $answers
     * @return array<string,mixed>
     */
    private function answer(string $method, string $id, ?int $storeId, array $answers): array
    {
        $this->calls[] = "$method $id $storeId";
        if (!preg_match('/^[A-Za-z0-9-]{1,64}$/', $id)) {
            throw new \InvalidArgumentException('unsafe id');
        }
        $answer = $answers[$id] ?? new ApiException('HTTP 404', 404, '{}');
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        return $answer;
    }

    /**
     * An active quote on store 2 bound to $leadId.
     *
     * @param string|null $leadId
     * @return Quote
     */
    private function quote(?string $leadId = self::LEAD_ID): Quote
    {
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(42);
        $quote->method('getStoreId')->willReturn(2);
        $quote->method('getData')->willReturnMap([['paypossible_lead_id', null, $leadId]]);
        return $quote;
    }

    /**
     * @return array<string,array{array<string,mixed>,array<string,mixed>}>
     */
    public static function referenceShapeProvider(): array
    {
        return [
            'nested objects' => [
                ['id' => self::LEAD_ID, 'loans' => [['id' => 'loan-1', 'originator' => ['key' => 'x']]]],
                ['id' => 'loan-1', 'orders' => [['id' => 'order-1', 'status' => 'approved']]],
            ],
            'URLs' => [
                ['id' => self::LEAD_ID, 'loans' => ['https://app.paypossible.com/api/v1/loans/loan-1/']],
                ['id' => 'loan-1', 'orders' => ['https://app.paypossible.com/api/v1/orders/order-1/']],
            ],
        ];
    }

    /**
     * @dataProvider referenceShapeProvider
     * @param array<string,mixed> $lead
     * @param array<string,mixed> $loan
     */
    #[DataProvider('referenceShapeProvider')]
    public function testOrdersAreFoundThroughTheLeadsLoansWithTheQuotesStore(array $lead, array $loan): void
    {
        $this->leads[self::LEAD_ID] = $lead;
        $this->loans['loan-1'] = $loan;
        $this->results['order-1'] = CallbackProcessor::RESULT_PLACED;

        $result = $this->recovery()->recover($this->quote());

        $this->assertSame(CallbackProcessor::RESULT_PLACED, $result);
        $this->assertSame(
            ['getLead ' . self::LEAD_ID . ' 2', 'getLoan loan-1 2', 'processOrder order-1 2'],
            $this->calls
        );
    }

    public function testRecoveryStopsOnceAnOrderIsPlaced(): void
    {
        $this->leads[self::LEAD_ID] = ['loans' => [['id' => 'loan-1'], ['id' => 'loan-2']]];
        $this->loans['loan-1'] = ['orders' => [['id' => 'order-1'], ['id' => 'order-2']]];
        $this->loans['loan-2'] = ['orders' => [['id' => 'order-3']]];
        $this->results['order-1'] = CallbackProcessor::RESULT_REJECTED;
        $this->results['order-2'] = CallbackProcessor::RESULT_PLACED;

        $this->recovery()->recover($this->quote());

        $this->assertSame(
            ['getLead ' . self::LEAD_ID . ' 2', 'getLoan loan-1 2', 'processOrder order-1 2', 'processOrder order-2 2'],
            $this->calls
        );
    }

    public function testAnOrderAlreadyPlacedEndsRecovery(): void
    {
        $this->leads[self::LEAD_ID] = ['loans' => [['id' => 'loan-1']]];
        $this->loans['loan-1'] = ['orders' => [['id' => 'order-1']]];
        $this->results['order-1'] = CallbackProcessor::RESULT_DUPLICATE;

        $this->assertSame(CallbackProcessor::RESULT_DUPLICATE, $this->recovery()->recover($this->quote()));
    }

    public function testFailedLeadLookupIsLoggedAndRecoversNothing(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->leads[self::LEAD_ID] = new ApiException('HTTP 503', 503, '{}');
        $this->logger->expects($this->once())->method('warning');

        $this->assertNull($this->recovery()->recover($this->quote()));
        $this->assertSame(['getLead ' . self::LEAD_ID . ' 2'], $this->calls);
    }

    public function testFailedLoanLookupMovesOnToTheNextLoan(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->leads[self::LEAD_ID] = ['loans' => [['id' => 'loan-1'], ['id' => 'loan-2']]];
        $this->loans['loan-1'] = new ApiException('HTTP 500', 500, '{}');
        $this->loans['loan-2'] = ['orders' => [['id' => 'order-2']]];
        $this->results['order-2'] = CallbackProcessor::RESULT_PLACED;
        $this->logger->expects($this->once())->method('warning');

        $this->assertSame(CallbackProcessor::RESULT_PLACED, $this->recovery()->recover($this->quote()));
    }

    public function testUnsafeLoanIdIsSkipped(): void
    {
        $this->leads[self::LEAD_ID] = ['loans' => [['id' => 'x/../../merchants/1'], ['id' => 'loan-2']]];
        $this->loans['loan-2'] = ['orders' => [['id' => 'order-2']]];
        $this->results['order-2'] = CallbackProcessor::RESULT_PLACED;

        $this->assertSame(CallbackProcessor::RESULT_PLACED, $this->recovery()->recover($this->quote()));
    }

    public function testLeadWithoutLoansRecoversNothing(): void
    {
        $this->leads[self::LEAD_ID] = ['id' => self::LEAD_ID];

        $this->assertNull($this->recovery()->recover($this->quote()));
    }

    public function testQuoteWithoutLeadMakesNoApiCall(): void
    {
        $this->assertNull($this->recovery()->recover($this->quote(null)));
        $this->assertSame([], $this->calls);
    }

    public function testFailureToPlaceAVerifiedOrderIsLoggedAndEndsRecovery(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->processor = $this->createStub(CallbackProcessor::class);
        $this->leads[self::LEAD_ID] = ['loans' => [['id' => 'loan-1']]];
        $this->loans['loan-1'] = ['orders' => [['id' => 'order-1']]];
        $client = $this->createStub(Client::class);
        $client->method('getLead')->willReturn($this->leads[self::LEAD_ID]);
        $client->method('getLoan')->willReturn($this->loans['loan-1']);
        $this->processor->method('processOrder')->willThrowException(new \RuntimeException('Out of stock'));
        $this->logger->expects($this->once())->method('error');

        $result = (new OrderRecovery($client, $this->processor, $this->logger))->recover($this->quote());

        $this->assertSame(CallbackProcessor::RESULT_REJECTED, $result);
    }
}
