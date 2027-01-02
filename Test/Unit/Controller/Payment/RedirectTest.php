<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Controller\Payment;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect as RedirectResult;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PayPossible\PaymentGateway\Controller\Payment\Redirect;
use PayPossible\PaymentGateway\Model\CallbackProcessor;
use PayPossible\PaymentGateway\Model\OrderRecovery;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RedirectTest extends TestCase
{
    private const QUOTE_ID = 42;

    /**
     * @var int|null The checkout session's quote id.
     */
    private $sessionQuoteId = self::QUOTE_ID;

    /**
     * @var Quote|null The quote the repository has, if any.
     */
    private $quote;

    /**
     * @var Order[] Orders placed for the quote, as the order search finds them.
     */
    private $placedOrders = [];

    /**
     * @var Order|null What a recovery run places, if anything.
     */
    private $recoveredOrder;

    /**
     * @var array<string,mixed> What the controller stored in the checkout session.
     */
    private $sessionData = [];

    /**
     * @var string|null Where the shopper was redirected.
     */
    private $redirectPath;

    /**
     * @var ManagerInterface|MockObject
     */
    private $messageManager;

    /**
     * @var OrderRecovery|MockObject
     */
    private $recovery;

    protected function setUp(): void
    {
        $this->messageManager = $this->createStub(ManagerInterface::class);
        $this->recovery = $this->createStub(OrderRecovery::class);
        $this->quote = $this->quote(true);
    }

    /**
     * The controller under test, built from the current doubles.
     *
     * @return Redirect
     */
    private function controller(): Redirect
    {
        $result = $this->createStub(RedirectResult::class);
        $result->method('setPath')->willReturnCallback(function ($path) use ($result) {
            $this->redirectPath = $path;
            return $result;
        });
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($result);
        $context = $this->createStub(Context::class);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);

        $session = $this->createStub(CheckoutSession::class);
        $session->method('getQuoteId')->willReturnCallback(fn () => $this->sessionQuoteId);
        // The last-order setters are magic, handled by SessionManager::__call().
        $session->method('__call')->willReturnCallback(function ($method, $args) use ($session) {
            $this->sessionData[$method] = $args[0] ?? null;
            return $session;
        });

        $quoteRepository = $this->createStub(CartRepositoryInterface::class);
        $quoteRepository->method('get')->willReturnCallback(function ($id) {
            if ($this->quote === null || $id !== self::QUOTE_ID) {
                throw new NoSuchEntityException(__('No such quote'));
            }
            return $this->quote;
        });

        $criteriaBuilder = $this->createStub(SearchCriteriaBuilder::class);
        $criteriaBuilder->method('addFilter')->willReturnSelf();
        $criteriaBuilder->method('create')->willReturn($this->createStub(SearchCriteria::class));
        $orderRepository = $this->createStub(OrderRepositoryInterface::class);
        $orderRepository->method('getList')->willReturnCallback(function () {
            $results = $this->createStub(OrderSearchResultInterface::class);
            $results->method('getItems')->willReturn($this->placedOrders);
            return $results;
        });

        $this->recovery->method('recover')->willReturnCallback(function () {
            if ($this->recoveredOrder === null) {
                return CallbackProcessor::RESULT_REJECTED;
            }
            $this->placedOrders = [$this->recoveredOrder];
            return CallbackProcessor::RESULT_PLACED;
        });

        return new Redirect(
            $context,
            $this->messageManager,
            $this->createStub(LoggerInterface::class),
            $session,
            $quoteRepository,
            $orderRepository,
            $criteriaBuilder,
            $this->recovery
        );
    }

    /**
     * A quote GetCart bound to a lead.
     *
     * @param bool $active Whether it's still active, i.e. no order has been placed from it yet
     * @return Quote
     */
    private function quote(bool $active): Quote
    {
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(self::QUOTE_ID);
        $quote->method('getIsActive')->willReturn($active);
        $quote->method('getData')->willReturnMap([['paypossible_lead_id', null, 'lead-1']]);
        return $quote;
    }

    /**
     * An order placed from the quote.
     *
     * @return Order
     */
    private function order(): Order
    {
        $order = $this->createStub(Order::class);
        $order->method('getEntityId')->willReturn(7);
        $order->method('getIncrementId')->willReturn('000000007');
        $order->method('getStatus')->willReturn('processing');
        return $order;
    }

    public function testOrderTheCallbackPlacedIsShownOnTheSuccessPage(): void
    {
        $this->recovery = $this->createMock(OrderRecovery::class);
        $this->quote = $this->quote(false);
        $this->placedOrders = [$this->order()];
        $this->recovery->expects($this->never())->method('recover');

        $this->controller()->execute();

        $this->assertSame('checkout/onepage/success', $this->redirectPath);
        $this->assertSame(
            [
                'setLastQuoteId' => self::QUOTE_ID,
                'setLastSuccessQuoteId' => self::QUOTE_ID,
                'setLastOrderId' => 7,
                'setLastRealOrderId' => '000000007',
                'setLastOrderStatus' => 'processing',
            ],
            $this->sessionData
        );
    }

    public function testOrderRecoveredOnReturnIsShownOnTheSuccessPage(): void
    {
        $this->recoveredOrder = $this->order();

        $this->controller()->execute();

        $this->assertSame('checkout/onepage/success', $this->redirectPath);
        $this->assertSame(7, $this->sessionData['setLastOrderId'] ?? null);
    }

    public function testApplicationStillInProgressReturnsToTheCartWithANotice(): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->messageManager->expects($this->once())->method('addNoticeMessage')
            ->with($this->callback(fn ($message) => str_contains((string) $message, 'still being processed')));

        $this->controller()->execute();

        $this->assertSame('checkout/cart', $this->redirectPath);
        $this->assertSame([], $this->sessionData);
    }

    public function testNoCheckoutQuoteReturnsToTheCart(): void
    {
        $this->recovery = $this->createMock(OrderRecovery::class);
        $this->sessionQuoteId = null;
        $this->recovery->expects($this->never())->method('recover');

        $this->controller()->execute();

        $this->assertSame('checkout/cart', $this->redirectPath);
    }

    public function testQuoteThatNoLongerExistsReturnsToTheCart(): void
    {
        $this->quote = null;

        $this->controller()->execute();

        $this->assertSame('checkout/cart', $this->redirectPath);
    }
}
