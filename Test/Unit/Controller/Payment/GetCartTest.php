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
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\HttpMethodMap;
use Magento\Framework\App\Request\HttpMethodValidator;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Payment;
use PayPossible\PaymentGateway\Controller\Payment\GetCart;
use PayPossible\PaymentGateway\Helper\Data;
use Psr\Log\LoggerInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\CartBuilder;
use PayPossible\PaymentGateway\Model\PaymentMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class GetCartTest extends TestCase
{
    use TestDoubleTrait;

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
     * @var LoggerInterface|MockObject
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
     * @var int|null HTTP status set on the JSON result, if any.
     */
    private $responseCode;

    /**
     * @var bool Whether the request's form key is valid.
     */
    private $formKeyIsValid = true;

    /**
     * @var bool Whether PayPossible is enabled.
     */
    private $methodIsActive = true;

    /**
     * @var callable Builds the controller from the doubles the test has chosen.
     */
    private $makeController;

    /**
     * @var GetCart|null
     */
    private $controller;

    protected function setUp(): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParams')->willReturn(['email' => 'shopper@example.test']);

        $jsonResult = $this->createStub(Json::class);
        $jsonResult->method('setHeader')->willReturnSelf();
        $jsonResult->method('setData')->willReturnCallback(function ($data) use ($jsonResult) {
            $this->browserResponse = $data;
            return $jsonResult;
        });
        $jsonResult->method('setHttpResponseCode')->willReturnCallback(function ($code) use ($jsonResult) {
            $this->responseCode = $code;
            return $jsonResult;
        });
        $jsonResultFactory = $this->createStub(JsonFactory::class);
        $jsonResultFactory->method('create')->willReturn($jsonResult);

        $this->quote = $this->createQuote();
        $checkoutSession = $this->createStub(CheckoutSession::class);
        $checkoutSession->method('getQuote')->willReturn($this->quote);

        $helper = $this->createStub(Data::class);
        $helper->method('getApiUrl')->willReturn('app-staging.paypossible.com');
        $helper->method('getIsActive')->willReturnCallback(fn () => $this->methodIsActive);
        $helper->method('getConfigValue')->willReturnMap([['merchant_id', 'merchant-id']]);

        $urlBuilder = $this->createStub(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturn('https://store.example.test/paypossible/payment/x/');

        $this->client = $this->createStub(Client::class);
        $this->cartBuilder = $this->createStub(CartBuilder::class);
        $this->quoteRepository = $this->createStub(CartRepositoryInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $formKeyValidator = $this->createStub(FormKeyValidator::class);
        $formKeyValidator->method('validate')->willReturnCallback(fn () => $this->formKeyIsValid);

        $this->makeController = fn (): GetCart => $this->newObject(GetCart::class, [
            'context' => $this->newObject(Context::class, ['request' => $request]),
            'jsonResultFactory' => $jsonResultFactory,
            'helper' => $helper,
            'checkoutSession' => $checkoutSession,
            'urlBuilder' => $urlBuilder,
            'logger' => $this->logger,
            'client' => $this->client,
            'cartBuilder' => $this->cartBuilder,
            'quoteRepository' => $this->quoteRepository,
            'formKeyValidator' => $formKeyValidator,
        ]);
    }

    /**
     * The controller under test, built once from the current doubles.
     *
     * @return GetCart
     */
    private function controller(): GetCart
    {
        return $this->controller ??= ($this->makeController)();
    }

    public function testGetIsRefusedAndPostIsAllowedByMagentosMethodCheck(): void
    {
        // Core's validator, with the map Magento configures for storefront requests.
        $validator = new HttpMethodValidator(
            new HttpMethodMap(['GET' => HttpGetActionInterface::class, 'POST' => HttpPostActionInterface::class]),
            $this->createStub(LoggerInterface::class)
        );
        $post = $this->createStub(HttpRequest::class);
        $post->method('getMethod')->willReturn('POST');
        $get = $this->createStub(HttpRequest::class);
        $get->method('getMethod')->willReturn('GET');

        $validator->validate($post, $this->controller());
        $this->expectException(InvalidRequestException::class);
        $validator->validate($get, $this->controller());
    }

    /**
     * @return array<string,array{callable}>
     */
    public static function refusedRequestProvider(): array
    {
        return [
            'invalid form key' => [fn (self $test) => $test->formKeyIsValid = false],
            'PayPossible disabled' => [fn (self $test) => $test->methodIsActive = false],
            'quote no longer active' => [fn (self $test) => $test->quote->setData('is_active', 0)],
            'quote has no items' => [fn (self $test) => $test->quote->setData('items_count', 0)],
            'another payment method chosen' => [
                fn (self $test) => $test->quote->getPayment()->setData('method', 'checkmo'),
            ],
        ];
    }

    /**
     * @dataProvider refusedRequestProvider
     * @param callable $arrange
     */
    #[DataProvider('refusedRequestProvider')]
    public function testRefusedRequestStartsNoApplication(callable $arrange): void
    {
        $this->client = $this->createMock(Client::class);
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $arrange($this);
        $this->client->expects($this->never())->method('createCart');
        $this->client->expects($this->never())->method('createLead');
        $this->quoteRepository->expects($this->never())->method('save');
        $this->logger->expects($this->once())->method('warning');

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
        $this->assertSame(['error' => GetCart::ERROR_MESSAGE], $this->browserResponse);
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

        $this->controller()->execute();

        $this->assertSame(['id' => self::LEAD_ID, 'app_url' => self::APP_URL], $this->browserResponse);
    }

    public function testBuiltCartIsSentAndLeadReferencesIt(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->cartBuilder = $this->createMock(CartBuilder::class);
        $this->cartBuilder->expects($this->once())->method('build')->with($this->quote)->willReturn(self::CART);
        $this->client->expects($this->once())->method('createCart')->with(self::CART)
            ->willReturn(['url' => self::CART_URL]);
        $this->client->expects($this->once())->method('createLead')
            ->with($this->callback(fn (array $lead) => $lead['cart'] === ['url' => self::CART_URL]))
            ->willReturn(['id' => self::LEAD_ID, 'app_url' => self::APP_URL]);

        $this->controller()->execute();
    }

    public function testLeadIdIsBoundToQuote(): void
    {
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->givenCartCreated();
        $this->client->method('createLead')->willReturn(['id' => self::LEAD_ID, 'app_url' => self::APP_URL]);
        $this->quoteRepository->expects($this->once())->method('save')->with($this->quote);

        $this->controller()->execute();

        $this->assertSame(self::LEAD_ID, $this->quote->getData('paypossible_lead_id'));
    }

    public function testGuestEmailIsStoredOnQuote(): void
    {
        $this->givenCartCreated();
        $this->client->method('createLead')->willReturn(['id' => self::LEAD_ID, 'app_url' => self::APP_URL]);

        $this->controller()->execute();

        $this->assertSame('shopper@example.test', $this->quote->getCustomerEmail());
    }

    public function testCartThatCannotBeFinancedReturnsErrorWithoutCallingApi(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->cartBuilder->method('build')->willThrowException(new LocalizedException(__('Unsupported totals')));
        $this->client->expects($this->never())->method('createCart');
        $this->logger->expects($this->once())->method('error');

        $this->controller()->execute();

        $this->assertSame(['error' => GetCart::ERROR_MESSAGE], $this->browserResponse);
    }

    public function testCartApiFailureReturnsGenericErrorWithoutCreatingLead(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->cartBuilder->method('build')->willReturn(self::CART);
        $this->client->method('createCart')->willThrowException(new ApiException('HTTP 401', 401, '{"detail":"x"}'));
        $this->client->expects($this->never())->method('createLead');
        $this->logger->expects($this->once())->method('error');

        $this->controller()->execute();

        $this->assertSame(['error' => GetCart::ERROR_MESSAGE], $this->browserResponse);
    }

    public function testLeadApiFailureReturnsGenericErrorAndBindsNothing(): void
    {
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->givenCartCreated();
        $this->client->method('createLead')->willThrowException(new ApiException('HTTP 400', 400, '{"personal":{}}'));
        $this->quoteRepository->expects($this->never())->method('save');
        $this->logger->expects($this->once())->method('error');

        $this->controller()->execute();

        $this->assertSame(['error' => GetCart::ERROR_MESSAGE], $this->browserResponse);
    }

    public function testLeadResponseWithoutAppUrlReturnsGenericError(): void
    {
        $this->quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $this->givenCartCreated();
        $this->client->method('createLead')->willReturn(['id' => self::LEAD_ID, 'token' => 'applicant-jwt']);
        $this->quoteRepository->expects($this->never())->method('save');

        $this->controller()->execute();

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
        $address = $this->partialStub(Address::class, ['getStreet', 'getRegionCode']);
        $address->method('getStreet')->willReturn(['1 Main St']);
        $address->method('getRegionCode')->willReturn('CA');
        $address->setData(['telephone' => '5555550100', 'city' => 'San Francisco', 'postcode' => '94105']);

        // Saved by the checkout's set-payment-information call before GetCart runs.
        $payment = $this->partialStub(Payment::class);
        $payment->setData('method', PaymentMethod::METHOD_CODE);

        $quote = $this->partialStub(Quote::class, ['getId', 'getShippingAddress', 'getBillingAddress', 'getPayment']);
        $quote->method('getId')->willReturn(42);
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('getBillingAddress')->willReturn($address);
        $quote->method('getPayment')->willReturn($payment);
        // No customer_id: a guest quote.
        $quote->setData([
            'customer_firstname' => 'Ann',
            'customer_lastname' => 'Smith',
            'remote_ip' => '203.0.113.5',
            'is_active' => 1,
            'items_count' => 1,
        ]);

        return $quote;
    }
}
