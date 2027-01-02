<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Plugin;

use Magento\Directory\Model\Currency;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\RefundAdapterInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Plugin\RefundAdapterPlugin;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RefundAdapterPluginTest extends TestCase
{
    use TestDoubleTrait;

    private const PP_ORDER_ID = '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b';

    /**
     * In v1, an action PayPossible allows is the URL to perform it; one it doesn't is null.
     */
    private const REFUND_URL = 'https://app-staging.paypossible.com/api/v1/orders/' . self::PP_ORDER_ID . '/refund/';

    /**
     * @var Client|MockObject
     */
    private $client;

    /**
     * @var ManagerInterface|MockObject
     */
    private $messageManager;

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    protected function setUp(): void
    {
        $this->client = $this->createStub(Client::class);
        $this->messageManager = $this->createStub(ManagerInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    public function testOrderWithoutPayPossibleIdIsNotChecked(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->client->expects($this->never())->method('getOrder');

        $this->refund($this->creditMemo(10.0), $this->order(null, 100.0));
    }

    public function testFullFirstRefundThatPayPossibleAllowsGoesAhead(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->client->expects($this->once())->method('getOrder')->with(self::PP_ORDER_ID)
            ->willReturn($this->payPossibleOrder(['refund' => self::REFUND_URL]));
        $this->messageManager->expects($this->never())->method('addWarningMessage');

        $this->refund($this->creditMemo(100.0), $this->order(self::PP_ORDER_ID, 100.0));
    }

    public function testRefundIsCheckedWithTheOrdersWebsiteCredentials(): void
    {
        $this->client = $this->createMock(Client::class);
        $order = $this->order(self::PP_ORDER_ID, 100.0);
        $order->setData('store_id', 2);
        $this->client->expects($this->once())->method('getOrder')->with(self::PP_ORDER_ID, 2)
            ->willReturn($this->payPossibleOrder(['refund' => self::REFUND_URL]));

        $this->refund($this->creditMemo(100.0), $order);
    }

    public function testRefundAllowedInTheV2ShapeGoesAhead(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->client->expects($this->once())->method('getOrder')
            ->willReturn($this->payPossibleOrder(['refund' => true]));

        $this->refund($this->creditMemo(100.0), $this->order(self::PP_ORDER_ID, 100.0));
    }

    public function testAmountsAreComparedAfterRounding(): void
    {
        $this->client->method('getOrder')->willReturn($this->payPossibleOrder(['refund' => self::REFUND_URL]));

        $this->refund($this->creditMemo(100.004), $this->order(self::PP_ORDER_ID, 100.0));
        $this->addToAssertionCount(1);
    }

    /**
     * @return array
     */
    public static function partialRefundProvider(): array
    {
        return [
            'fewer items' => [60.0],
            'shipping left out' => [95.0],
            'adjustment fee' => [90.0],
            'zero total' => [0.0],
        ];
    }

    /**
     * @dataProvider partialRefundProvider
     */
    #[DataProvider('partialRefundProvider')]
    public function testPartialRefundIsRefusedWithoutAskingPayPossible(float $creditMemoTotal): void
    {
        $this->client = $this->createMock(Client::class);
        $this->client->expects($this->never())->method('getOrder');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('PayPossible orders can only be refunded in full');
        $this->refund($this->creditMemo($creditMemoTotal), $this->order(self::PP_ORDER_ID, 100.0));
    }

    public function testPartialRefundMessageNamesBothAmounts(): void
    {
        try {
            $this->refund($this->creditMemo(60.0), $this->order(self::PP_ORDER_ID, 100.0));
            $this->fail('Expected the partial refund to be refused.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('refunds $60.00 of the $100.00 paid', $e->getMessage());
        }
    }

    /**
     * @return array
     */
    public static function alreadyRefundedProvider(): array
    {
        return [
            'zero-total second credit memo' => [0.0],
            'second full credit memo' => [100.0],
        ];
    }

    /**
     * @dataProvider alreadyRefundedProvider
     */
    #[DataProvider('alreadyRefundedProvider')]
    public function testOrderAlreadyRefundedIsRefusedWithoutAskingPayPossible(float $creditMemoTotal): void
    {
        $this->client = $this->createMock(Client::class);
        $this->client->expects($this->never())->method('getOrder');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('already been refunded');
        $this->refund($this->creditMemo($creditMemoTotal), $this->order(self::PP_ORDER_ID, 100.0, 100.0));
    }

    /**
     * @return array
     */
    public static function refundNotAllowedProvider(): array
    {
        return [
            'refund null' => [['ship' => null, 'cancel' => null, 'refund' => null]],
            'refund missing' => [['ship' => self::REFUND_URL]],
            'refund empty' => [['refund' => '']],
            'refund false, as v2 says it' => [['refund' => false]],
            'no actions' => [null],
        ];
    }

    /**
     * @dataProvider refundNotAllowedProvider
     */
    #[DataProvider('refundNotAllowedProvider')]
    public function testRefundPayPossibleDoesNotAllowIsRefused(?array $actions): void
    {
        $this->client->method('getOrder')->willReturn($this->payPossibleOrder($actions, 'refunded'));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('PayPossible does not allow a refund of this order (status "refunded")');
        $this->refund($this->creditMemo(100.0), $this->order(self::PP_ORDER_ID, 100.0));
    }

    /**
     * @return array
     */
    public static function lookupFailureProvider(): array
    {
        return [
            'server error' => [new ApiException('HTTP 500', 500, '{"detail":"Internal error."}'), 'Internal error.'],
            'transport error' => [new ApiException('GET orders/ failed: timeout', 0), 'timeout'],
            'forbidden' => [new ApiException('HTTP 403', 403, '{"detail":"Not permitted."}'), 'Not permitted.'],
        ];
    }

    /**
     * @dataProvider lookupFailureProvider
     */
    #[DataProvider('lookupFailureProvider')]
    public function testFailedLookupRefusesTheRefundAndIsLogged(ApiException $failure, string $reason): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->client->method('getOrder')->willThrowException($failure);
        $this->logger->expects($this->once())->method('error');

        try {
            $this->refund($this->creditMemo(100.0), $this->order(self::PP_ORDER_ID, 100.0));
            $this->fail('Expected the refund to be refused.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('PayPossible could not confirm the refund', $e->getMessage());
            $this->assertStringContainsString($reason, $e->getMessage());
        }
    }

    /**
     * @return array
     */
    public static function nothingAtPayPossibleProvider(): array
    {
        return [
            'unknown order' => [new ApiException('HTTP 404', 404, '{"detail":"Not found."}')],
            'unsafe stored id' => [new \InvalidArgumentException('Refusing unsafe PayPossible id.')],
        ];
    }

    /**
     * @dataProvider nothingAtPayPossibleProvider
     */
    #[DataProvider('nothingAtPayPossibleProvider')]
    public function testOrderPayPossibleCannotHoldIsRefundedWithAWarning(\Exception $failure): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->client->method('getOrder')->willThrowException($failure);
        $this->messageManager->expects($this->once())->method('addWarningMessage');

        $this->refund($this->creditMemo(100.0), $this->order(self::PP_ORDER_ID, 100.0));
    }

    /**
     * Run the plugin the way the refund adapter interceptor does.
     *
     * @param Creditmemo $creditMemo
     * @param Order $order
     * @return void
     */
    private function refund(Creditmemo $creditMemo, Order $order): void
    {
        $priceCurrency = $this->createStub(PriceCurrencyInterface::class);
        $priceCurrency->method('round')->willReturnCallback(fn ($amount) => round((float) $amount, 2));

        $plugin = new RefundAdapterPlugin($this->client, $priceCurrency, $this->messageManager, $this->logger);
        $this->assertNull(
            $plugin->beforeRefund($this->createStub(RefundAdapterInterface::class), $creditMemo, $order, false)
        );
    }

    /**
     * @param float $baseGrandTotal
     * @return Creditmemo
     */
    private function creditMemo(float $baseGrandTotal): Creditmemo
    {
        $creditMemo = $this->partialStub(Creditmemo::class);
        $creditMemo->setData('base_grand_total', $baseGrandTotal);
        return $creditMemo;
    }

    /**
     * @param string|null $paypossibleOrderId
     * @param float $baseTotalPaid
     * @param float|null $baseTotalRefunded
     * @return Order
     */
    private function order(?string $paypossibleOrderId, float $baseTotalPaid, ?float $baseTotalRefunded = null): Order
    {
        $currency = $this->createStub(Currency::class);
        $currency->method('formatTxt')->willReturnCallback(fn ($amount) => sprintf('$%.2f', $amount));

        $order = $this->partialStub(Order::class, ['getBaseCurrency']);
        $order->method('getBaseCurrency')->willReturn($currency);
        $order->setData('paypossible_order_id', $paypossibleOrderId);
        $order->setData('base_total_paid', $baseTotalPaid);
        $order->setData('base_total_refunded', $baseTotalRefunded);
        return $order;
    }

    /**
     * @param array|null $actions
     * @param string $status
     * @return array
     */
    private function payPossibleOrder(?array $actions, string $status = 'shipped'): array
    {
        $order = ['id' => self::PP_ORDER_ID, 'status' => $status];
        if ($actions !== null) {
            $order['actions'] = $actions;
        }
        return $order;
    }
}
