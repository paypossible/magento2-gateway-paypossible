<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Model\Api;

use PayPossible\PaymentGateway\Model\Api\OrderMerchant;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderMerchantTest extends TestCase
{
    private const UUID = '3c0dfda3-0000-4440-81a1-76803a6ad8a2';

    /**
     * @return array<string,array{array<string,mixed>,string,bool}>
     */
    public static function orderProvider(): array
    {
        // A v1 order's merchant, as GET orders/:id/ returns it.
        $merchant = ['id' => self::UUID, 'code' => 'acme-furniture', 'name' => 'Acme Furniture'];
        return [
            'setting is the code' => [['merchant' => $merchant], 'acme-furniture', true],
            // v1 only accepts the code, so a UUID in the setting isn't a valid Merchant ID.
            'setting is the UUID' => [['merchant' => $merchant], self::UUID, false],
            'another merchant' => [['merchant' => $merchant], 'other-store', false],
            'setting empty' => [['merchant' => $merchant], '', false],
            'merchant without a code' => [['merchant' => ['id' => 'acme-furniture']], 'acme-furniture', false],
            'merchant is a URL string' => [
                ['merchant' => 'https://x/merchants/acme-furniture/'],
                'acme-furniture',
                false,
            ],
            'no merchant' => [['id' => 'x'], 'acme-furniture', false],
        ];
    }

    /**
     * @dataProvider orderProvider
     * @param array<string,mixed> $apiOrder
     * @param string $setting
     * @param bool $matches
     */
    #[DataProvider('orderProvider')]
    public function testIs(array $apiOrder, string $setting, bool $matches): void
    {
        $this->assertSame($matches, (new OrderMerchant($apiOrder))->is($setting));
    }
}
