<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Console\Command;

use Magento\Framework\App\State;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use PayPossible\PaymentGateway\Console\Command\AuditOrdersCommand;
use PayPossible\PaymentGateway\Model\OrderAuditor;
use PHPUnit\Framework\MockObject\MockObject;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class AuditOrdersCommandTest extends TestCase
{
    use TestDoubleTrait;

    /**
     * @var OrderAuditor|MockObject
     */
    private $auditor;

    /**
     * @var Order[]
     */
    private $orders;

    /**
     * @var CommandTester
     */
    private $tester;

    protected function setUp(): void
    {
        $this->orders = [
            $this->partialStub(Order::class),
            $this->partialStub(Order::class),
        ];

        $collection = $this->createStub(Collection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getItems')->willReturnCallback(fn () => $this->orders);
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        // Each test sets an expectation on audit(), so the auditor is a mock.
        $this->auditor = $this->createMock(OrderAuditor::class);

        $this->tester = new CommandTester(
            new AuditOrdersCommand($this->auditor, $collectionFactory, $this->createStub(State::class))
        );
    }

    public function testCleanAuditSucceeds(): void
    {
        $this->auditor->expects($this->once())->method('audit')->with($this->orders)->willReturn([]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('2 orders checked, none flagged', $this->tester->getDisplay());
    }

    public function testFlaggedOrdersAreListedAndFailTheCommand(): void
    {
        $this->auditor->expects($this->once())->method('audit')->willReturn([[
            'order' => '000000042',
            'paypossible_order_id' => 'FAKE-ORDER-1',
            'status' => null,
            'problems' => [OrderAuditor::UNKNOWN_TO_PAYPOSSIBLE => 'PayPossible has no such order for this merchant'],
        ]]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(1, $exitCode);
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('000000042', $display);
        $this->assertStringContainsString('FAKE-ORDER-1', $display);
        $this->assertStringContainsString('PayPossible has no such order for this merchant', $display);
        $this->assertStringContainsString('1 of 2 orders flagged', $display);
    }
}
