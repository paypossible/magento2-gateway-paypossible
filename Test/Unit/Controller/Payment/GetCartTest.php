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
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Session\SessionManagerInterface;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Framework\UrlInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PayPossible\PaymentGateway\Controller\Payment\GetCart;
use PayPossible\PaymentGateway\Helper\Data;
use PayPossible\PaymentGateway\Logger\Logger;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\CartBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class GetCartTest extends TestCase
{
    private const LEAD_ID = '0f1e2d3c-4b5a-4968-8776-655443322110';
    private const APP_URL = 'https://app-staging.paypossible.com/apply/0f1e2d3c/';
    private const CART_URL = 'https://app-staging.paypossible.com/api/v1/carts/42/';
    private const CART = ['items' => [['description' => 'Chair', 'price' => '25.00', 'quantity' => 1]]];

    /**
     * @var Client|MockObject
     */
    private $client;

    /**
     * @var CartBuilder|MockObject
     */
    private $cartBuilder;

    /**
     * @var CartRepositoryInterface|MockObject
     */
    private $quoteRepository;

    /**
     * @var Logger|MockObject
     */
    private $logger;

    /**
     * @var Quote
     */
    private $quote;

    /**
     * @var array|null Data handed to the JSON result, i.e. what the browser receives.
     */
    private $browserResponse;

    /**
     * @var GetCart
     */
    private $controller;

    protected function setUp(): void
    {
        $objectManager = new ObjectManager($this);

        $request = $this->createMock(RequestInterface::class);
        $request->method('getParams')->willReturn(['email' => 'shopper@example.test']);

        $jsonResult = $this->createMock(Json::class);
        $jsonResult->method('setHeader')->willReturnSelf();
        $jsonResult->method('setData')->willReturnCallback(function ($data) use ($jsonResult) {
            $this->browserResponse = $data;
            return $jsonResult;
        });
        $jsonResultFactory = $this->createMock(JsonFactory::class);
        $jsonResultFactory->method('create')->willReturn($jsonResult);

        $this->quote = $this->createQuote();
        $checkoutSession = $this->createMock(CheckoutSession::class);
        $checkoutSession->method('getQuote')->willReturn($this->quote);

        $helper = $this->createMock(Data::class);
        $helper->method('getApiUrl')->willReturn('app-staging.paypossible.com');
        $helper->method('getConfigValue')->willReturnMap([['merchant_id', 'merchant-id']]);

        $session = $this->getMockBuilder(SessionManagerInterface::class)
            ->addMethods(['setPayPossibleGuestUserEmail'])
            ->getMockForAbstractClass();

        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturn('https://store.example.test/paypossible/payment/x/');

        $this->client = $this->createMock(Client::class);
        $this->cartBuilder = $this->createMock(CartBuilder::class);
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->logger = $this->createMock(Logger::class);

        $this->controller = $objectManager->getObject(GetCart::class, [
            'context' => $objectManager->getObject(Context::class, ['request' => $request]),
            'jsonResultFactory' => $jsonResultFactory,
            'helper' => $helper,
            'checkoutSession' => $checkoutSession,
            'session' => $session,
            'urlBuilder' => $urlBuilder,
            'logger' => $this->logger,
            'client' => $this->client,
            'cartBuilder' => $this->cartBuilder,
            'quoteRepository' => $this->quoteRepository,
        ]);
    }

    public function testBrowserReceivesOnlyLeadIdAndAppUrl(): void
    {
        $this->givenCartCreated();
        $this->client->method('createLead')->willReturn([
            'id' => self::LEAD_ID,
            'app_url' => self::APP_URL,
            'token' => 'applicant-jwt',
            'callback_url' => 'https://store.example.test/paypossible/payment/success/',
            'personal' => ['email' => 'shopper@example.test'],
        ]);

        $this->controller->execute();

        $this->assertSame(['id' => self::LEAD_ID, 'app_url' => self::APP_URL], $this->browserResponse);
    }

    public function testBuiltCartIsSentAndLeadReferencesIt(): void
    {
        $this->cartBuilder->method('build')->with($this->quote)->willReturn(self::CART);
        $this->client->expects($this->once())->method('createCart')->with(self::CART)
            ->willReturn(['url' => self::CART_URL]);
        $this->client->expects($this->once())->method('createLead')
            ->with($this->callback(fn (array $lead) => $lead['cart'] === ['url' => self::CART_URL]))
            ->willReturn(['id' => self::LEAD_ID, 'app_url' => self::APP_URL]);

        $this->controller->execute();
    }

    public function testLeadIdIsBoundToQuote(): void
    {
        $this->givenCartCreated();
        $this->client->method('createLead')->willReturn(['id' => self::LEAD_ID, 'app_url' => self::APP_URL]);
        $this->quoteRepository->expects($this->once())->method('save')->with($this->quote);

        $this->controller->execute();

        $this->assertSame(self::LEAD_ID, $this->quote->getData('paypossible_lead_id'));
    }

    public function testGuestEmailIsStoredOnQuote(): void
    {
        $this->givenCartCreated();
        $this->client->method('createLead')->willReturn(['id' => self::LEAD_ID, 'app_url' => self::APP_URL]);

        $this->controller->execute();

        $this->assertSame('shopper@example.test', $this->quote->getCustomerEmail());
    }

    public function testCartThatCannotBeFinancedReturnsErrorWithoutCallingApi(): void
    {
        $this->cartBuilder->method('build')->willThrowException(new LocalizedException(__('Unsupported totals')));
        $this->client->expects($this->never())->method('createCart');
        $this->logger->expects($this->once())->method('error');

        $this->controller->execute();

        $this->assertSame(['error' => GetCart::ERROR_MESSAGE], $this->browserResponse);
    }

    public function testCartApiFailureReturnsGenericErrorWithoutCreatingLead(): void
    {
        $this->cartBuilder->method('build')->willReturn(self::CART);
        $this->client->method('createCart')->willThrowException(new ApiException('HTTP 401', 401, '{"detail":"x"}'));
        $this->client->expects($this->never())->method('createLead');
        $this->logger->expects($this->once())->method('error');

        $this->controller->execute();

        $this->assertSame(['error' => GetCart::ERROR_MESSAGE], $this->browserResponse);
    }

    public function testLeadApiFailureReturnsGenericErrorAndBindsNothing(): void
    {
        $this->givenCartCreated();
        $this->client->method('createLead')->willThrowException(new ApiException('HTTP 400', 400, '{"personal":{}}'));
        $this->quoteRepository->expects($this->never())->method('save');
        $this->logger->expects($this->once())->method('error');

        $this->controller->execute();

        $this->assertSame(['error' => GetCart::ERROR_MESSAGE], $this->browserResponse);
    }

    public function testLeadResponseWithoutAppUrlReturnsGenericError(): void
    {
        $this->givenCartCreated();
        $this->client->method('createLead')->willReturn(['id' => self::LEAD_ID, 'token' => 'applicant-jwt']);
        $this->quoteRepository->expects($this->never())->method('save');

        $this->controller->execute();

        $this->assertSame(['error' => GetCart::ERROR_MESSAGE], $this->browserResponse);
    }

    /**
     * @return void
     */
    private function givenCartCreated(): void
    {
        $this->cartBuilder->method('build')->willReturn(self::CART);
        $this->client->method('createCart')->willReturn(['url' => self::CART_URL]);
    }

    /**
     * Build a guest quote with a shipping address, enough for GetCart to assemble the lead.
     *
     * @return Quote
     */
    private function createQuote(): Quote
    {
        $address = $this->getMockBuilder(Address::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getStreet', 'getRegionCode'])
            ->getMock();
        $address->method('getStreet')->willReturn(['1 Main St']);
        $address->method('getRegionCode')->willReturn('CA');
        $address->setData(['telephone' => '5555550100', 'city' => 'San Francisco', 'postcode' => '94105']);

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getShippingAddress', 'getBillingAddress'])
            ->getMock();
        $quote->method('getId')->willReturn(42);
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('getBillingAddress')->willReturn($address);
        // No customer_id: a guest quote.
        $quote->setData(['customer_firstname' => 'Ann', 'customer_lastname' => 'Smith', 'remote_ip' => '203.0.113.5']);

        return $quote;
    }
}
