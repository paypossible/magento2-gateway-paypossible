<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Cron;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote\Collection;
use Magento\Quote\Model\ResourceModel\Quote\CollectionFactory;
use Magento\Store\Model\App\Emulation;
use PayPossible\PaymentGateway\Cron\RecoverOrders;
use PayPossible\PaymentGateway\Model\OrderRecovery;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RecoverOrdersTest extends TestCase
{
    /**
     * @var array<int,string> Emulation and recovery calls, in order.
     */
    private $events = [];

    /**
     * @var array<int,array{string,mixed,mixed}> Filters applied to the quote collection.
     */
    private $filters = [];

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    protected function setUp(): void
    {
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    /**
     * Run the job over quotes on the given stores; recovering a quote whose id is in $failing throws.
     *
     * @param array<int,int> $storeByQuote Store id of each quote, by quote id
     * @param int[] $failing
     * @return void
     */
    private function runJob(array $storeByQuote, array $failing = []): void
    {
        $quotes = [];
        foreach ($storeByQuote as $quoteId => $storeId) {
            $quote = $this->createStub(Quote::class);
            $quote->method('getId')->willReturn($quoteId);
            $quote->method('getStoreId')->willReturn($storeId);
            $quotes[] = $quote;
        }

        $collection = $this->createStub(Collection::class);
        $collection->method('addFieldToFilter')->willReturnCallback(function ($field, $condition) use ($collection) {
            $this->filters[] = [$field, $condition];
            return $collection;
        });
        $collection->method('setOrder')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('getItems')->willReturn($quotes);
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $emulation = $this->createStub(Emulation::class);
        $emulation->method('startEnvironmentEmulation')->willReturnCallback(function ($storeId, $area) {
            $this->events[] = "start $storeId $area";
        });
        $emulation->method('stopEnvironmentEmulation')->willReturnCallback(function () use ($emulation) {
            $this->events[] = 'stop';
            return $emulation;
        });

        $recovery = $this->createStub(OrderRecovery::class);
        $recovery->method('recover')->willReturnCallback(function (Quote $quote) use ($failing) {
            $this->events[] = 'recover ' . $quote->getId();
            if (in_array($quote->getId(), $failing, true)) {
                throw new \RuntimeException('Database went away');
            }
            return null;
        });

        (new RecoverOrders($collectionFactory, $recovery, $emulation, $this->logger))->execute();
    }

    public function testEachQuoteIsRecoveredInItsOwnStore(): void
    {
        $this->runJob([42 => 1, 43 => 2]);

        $this->assertSame(
            ['start 1 frontend', 'recover 42', 'stop', 'start 2 frontend', 'recover 43', 'stop'],
            $this->events
        );
    }

    public function testOnlyActiveQuotesBoundToALeadRecentlyAreSelected(): void
    {
        $this->runJob([]);

        $fields = array_column($this->filters, 0);
        $this->assertSame(['is_active', 'paypossible_lead_id', 'updated_at'], $fields);
        $since = strtotime((string) ($this->filters[2][1]['gteq'] ?? ''));
        $this->assertEqualsWithDelta(time() - RecoverOrders::WINDOW_DAYS * 86400, $since, 60);
    }

    public function testAFailingQuoteIsLoggedAndTheRunContinues(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('error');

        $this->runJob([42 => 1, 43 => 1], [42]);

        $this->assertSame(
            ['start 1 frontend', 'recover 42', 'stop', 'start 1 frontend', 'recover 43', 'stop'],
            $this->events
        );
    }
}
