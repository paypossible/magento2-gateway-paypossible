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
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\Session\SessionManagerInterface;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Framework\UrlInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PayPossible\PaymentGateway\Controller\Payment\GetCart;
use PayPossible\PaymentGateway\Helper\Data;
use PayPossible\PaymentGateway\Logger\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class GetCartTest extends TestCase
{
    private const LEAD_ID = '0f1e2d3c-4b5a-4968-8776-655443322110';
    private const APP_URL = 'https://app-staging.paypossible.com/apply/0f1e2d3c/';

    /**
     * @var Curl|MockObject
     */
    private $curl;

    /**
     * @var Logger|MockObject
     */
    private $logger;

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

        $checkoutSession = $this->createMock(CheckoutSession::class);
        $checkoutSession->method('getQuote')->willReturn($this->createQuote());

        $helper = $this->createMock(Data::class);
        $helper->method('getApiUrl')->willReturn('app-staging.paypossible.com');
        $helper->method('getConfigValue')->willReturnMap([
            ['merchant_token', 'secret-merchant-token'],
            ['merchant_id', 'merchant-id'],
        ]);

        $session = $this->getMockBuilder(SessionManagerInterface::class)
            ->addMethods(['setPayPossibleGuestUserEmail'])
            ->getMockForAbstractClass();

        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturn('https://store.example.test/paypossible/payment/x/');

        $this->curl = $this->createMock(Curl::class);
        $this->logger = $this->createMock(Logger::class);

        $this->controller = $objectManager->getObject(GetCart::class, [
            'context' => $objectManager->getObject(Context::class, ['request' => $request]),
            'jsonResultFactory' => $jsonResultFactory,
            'helper' => $helper,
            'checkoutSession' => $checkoutSession,
            'session' => $session,
            'curl' => $this->curl,
            'urlBuilder' => $urlBuilder,
            'logger' => $this->logger,
        ]);
    }

    public function testBrowserReceivesOnlyLeadIdAndAppUrl(): void
    {
        $this->givenApiResponses(
            ['url' => 'https://app-staging.paypossible.com/api/v1/carts/42/'],
            [
                'id' => self::LEAD_ID,
                'app_url' => self::APP_URL,
                'token' => 'applicant-jwt',
                'callback_url' => 'https://store.example.test/paypossible/payment/success/',
                'personal' => ['email' => 'shopper@example.test'],
            ]
        );

        $this->controller->execute();

        $this->assertSame(['id' => self::LEAD_ID, 'app_url' => self::APP_URL], $this->browserResponse);
    }

    public function testCartFailureReturnsGenericErrorWithoutCreatingLead(): void
    {
        $this->curl->expects($this->once())->method('post');
        $this->givenApiResponses(['detail' => 'Invalid token.']);
        $this->logger->expects($this->once())->method('error');

        $this->controller->execute();

        $this->assertSame(['error' => GetCart::ERROR_MESSAGE], $this->browserResponse);
    }

    public function testLeadFailureReturnsGenericErrorWithoutLeakingApiResponse(): void
    {
        $this->givenApiResponses(
            ['url' => 'https://app-staging.paypossible.com/api/v1/carts/42/'],
            ['personal' => ['phone' => ['Enter a valid phone number.']], 'token' => 'applicant-jwt']
        );
        $this->logger->expects($this->once())->method('error');

        $this->controller->execute();

        $this->assertSame(['error' => GetCart::ERROR_MESSAGE], $this->browserResponse);
    }

    /**
     * Queue the bodies the PayPossible API returns, in call order (cart, then lead).
     *
     * @param array ...$bodies
     * @return void
     */
    private function givenApiResponses(array ...$bodies): void
    {
        $this->curl->method('getBody')->willReturnOnConsecutiveCalls(...array_map('json_encode', $bodies));
    }

    /**
     * Build an empty quote with a shipping address, enough for GetCart to assemble its payloads.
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
        $address->setData([
            'telephone' => '5555550100',
            'city' => 'San Francisco',
            'postcode' => '94105',
            'shipping_amount' => 0,
        ]);

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getShippingAddress', 'getAllVisibleItems'])
            ->getMock();
        $quote->method('getId')->willReturn(42);
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('getAllVisibleItems')->willReturn([]);
        $quote->setData(['customer_firstname' => 'Ann', 'customer_lastname' => 'Smith', 'remote_ip' => '203.0.113.5']);

        return $quote;
    }
}
