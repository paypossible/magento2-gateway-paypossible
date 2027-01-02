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

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use PayPossible\PaymentGateway\Model\Config;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    /**
     * Stored payment/paypossible/* values per store id; '' is the current store (no scope code). Encrypted fields are
     * stored as "enc:<value>".
     */
    private const STORED = [
        '' => [
            'active' => '1',
            'merchant_id' => 'enc:merchant-current',
            'merchant_token' => 'enc:token-current',
            'merchant_name' => 'Current Store Furniture',
            'sandbox_mode' => '1',
            'sandbox_domain' => 'app-staging.paypossible.com',
            'production_domain' => 'app.paypossible.com',
        ],
        2 => [
            'active' => '0',
            'merchant_id' => 'enc:merchant-two',
            'merchant_token' => 'enc:token-two',
            'merchant_name' => 'Second Website Furniture',
            'sandbox_mode' => '0',
            'sandbox_domain' => 'app-staging.paypossible.com',
            'production_domain' => 'app.paypossible.com',
        ],
    ];

    /**
     * @var Config
     */
    private $config;

    protected function setUp(): void
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(function ($path, $scope, $scopeCode = null) {
            $this->assertSame(ScopeInterface::SCOPE_STORE, $scope);
            $field = substr($path, strlen('payment/paypossible/'));
            return self::STORED[(string) $scopeCode][$field] ?? null;
        });
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnCallback(fn ($value) => substr((string) $value, strlen('enc:')));

        $this->config = new Config($scopeConfig, $encryptor);
    }

    public function testValuesAreReadForTheGivenStore(): void
    {
        $this->assertSame('Second Website Furniture', $this->config->getValue('merchant_name', 2));
    }

    public function testNoStoreReadsTheCurrentStore(): void
    {
        $this->assertSame('Current Store Furniture', $this->config->getValue('merchant_name'));
    }

    public function testMerchantIdAndTokenAreDecryptedForTheGivenStore(): void
    {
        $this->assertSame(
            ['merchant-two', 'token-two'],
            [$this->config->getMerchantId(2), $this->config->getMerchantToken(2)]
        );
    }

    public function testApiHostFollowsEachStoresTestMode(): void
    {
        $this->assertSame(
            ['app-staging.paypossible.com', 'app.paypossible.com'],
            [$this->config->getApiHost(), $this->config->getApiHost(2)]
        );
    }

    public function testIsActiveIsPerStore(): void
    {
        $this->assertSame([true, false], [$this->config->isActive(), $this->config->isActive(2)]);
    }

    public function testStoreIdOfAnOrder(): void
    {
        $order = $this->createStub(Order::class);
        $order->method('getStoreId')->willReturn('2');

        $this->assertSame(2, Config::storeIdOf($order));
    }

    public function testStoreIdOfAnOrderWhoseStoreWasDeletedIsNull(): void
    {
        // sales_order.store_id is set to NULL when the store is deleted; 0 would read the admin scope instead.
        $order = $this->createStub(Order::class);
        $order->method('getStoreId')->willReturn(null);

        $this->assertNull(Config::storeIdOf($order));
    }
}
