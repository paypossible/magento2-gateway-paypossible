<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Helper;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Encryption\EncryptorInterface;
use PayPossible\PaymentGateway\Helper\Data;
use PayPossible\PaymentGateway\Model\Config;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DataTest extends TestCase
{
    use TestDoubleTrait;

    /**
     * A helper whose payment/paypossible/active setting is $active.
     *
     * @param mixed $active
     * @return Data
     */
    private function helperWithActive($active): Data
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            ['payment/paypossible/active', 'store', null, $active],
        ]);

        return $this->newObject(Data::class, [
            'context' => $this->newObject(Context::class, ['scopeConfig' => $scopeConfig]),
            'config' => new Config($scopeConfig, $this->createStub(EncryptorInterface::class)),
        ]);
    }

    /**
     * @return array<string,array{mixed,bool}>
     */
    public static function activeProvider(): array
    {
        return [
            'enabled' => ['1', true],
            'disabled' => ['0', false],
            'never saved' => [null, false],
        ];
    }

    /**
     * @dataProvider activeProvider
     * @param mixed $active
     * @param bool $expected
     */
    #[DataProvider('activeProvider')]
    public function testIsActiveIsABoolean($active, bool $expected): void
    {
        $this->assertSame($expected, $this->helperWithActive($active)->getIsActive());
    }

    public function testConfigValueWithoutAFieldIsNull(): void
    {
        $this->assertNull($this->helperWithActive('1')->getConfigValue());
    }
}
