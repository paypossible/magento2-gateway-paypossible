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

use Magento\Framework\UrlInterface;
use PayPossible\PaymentGateway\Helper\Data;
use PayPossible\PaymentGateway\Model\PayPossibleConfigProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class PayPossibleConfigProviderTest extends TestCase
{
    use TestDoubleTrait;

    private const GET_CART_URL = 'https://store.example.test/paypossible/payment/getCart/';

    /**
     * @var Data|MockObject
     */
    private $helper;

    /**
     * @var PayPossibleConfigProvider
     */
    private $configProvider;

    protected function setUp(): void
    {
        $this->helper = $this->createStub(Data::class);
        $this->helper->method('getConfigValue')->willReturnMap([
            ['merchant_token', 'secret-merchant-token'],
            ['merchant_id', 'secret-merchant-id'],
        ]);
        $this->helper->method('getApiUrl')->willReturn('app-staging.paypossible.com');

        $urlBuilder = $this->createStub(UrlInterface::class);
        // A stub ignores with(); check the route in the callback instead.
        $urlBuilder->method('getUrl')->willReturnCallback(
            fn ($route) => $route === 'paypossible/payment/getCart'
                ? self::GET_CART_URL
                : throw new \UnexpectedValueException("Unexpected getUrl($route)")
        );

        $this->configProvider = $this->newObject(
            PayPossibleConfigProvider::class,
            ['helper' => $this->helper, 'urlBuilder' => $urlBuilder]
        );
    }

    public function testCheckoutConfigContainsOnlyWhatTheBrowserNeeds(): void
    {
        $this->helper->method('getIsActive')->willReturn('1');

        $this->assertSame(
            ['payment' => ['paypossible' => ['method' => 'paypossible', 'get_cart_url' => self::GET_CART_URL]]],
            $this->configProvider->getConfig()
        );
    }

    public function testCheckoutConfigNeverContainsMerchantCredentials(): void
    {
        $this->helper->method('getIsActive')->willReturn('1');

        $serialized = json_encode($this->configProvider->getConfig());

        $this->assertStringNotContainsString('secret-merchant-token', $serialized);
        $this->assertStringNotContainsString('secret-merchant-id', $serialized);
    }

    public function testCheckoutConfigIsEmptyWhenMethodIsInactive(): void
    {
        $this->helper->method('getIsActive')->willReturn('0');

        $this->assertSame([], $this->configProvider->getConfig());
    }
}
