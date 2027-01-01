<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Etc;

use PayPossible\PaymentGateway\Model\PaymentMethod;
use PHPUnit\Framework\TestCase;

/**
 * The defaults etc/config.xml gives a fresh install.
 */
class ConfigDefaultsTest extends TestCase
{
    /**
     * @return \SimpleXMLElement The payment/paypossible defaults
     */
    private function defaults(): \SimpleXMLElement
    {
        $config = simplexml_load_file(dirname(__DIR__, 3) . '/etc/config.xml');
        $this->assertInstanceOf(\SimpleXMLElement::class, $config);
        return $config->default->payment->paypossible;
    }

    public function testNoMerchantDetailsAreShipped(): void
    {
        // They are sent to PayPossible with ship, cancel and refund, so only the merchant's own values may be used.
        $merchantDefaults = [];
        foreach ($this->defaults()->children() as $name => $value) {
            if (str_starts_with($name, 'merchant_')) {
                $merchantDefaults[$name] = (string) $value;
            }
        }

        $this->assertSame([], $merchantDefaults);
    }

    public function testTestModeStaysOnByDefault(): void
    {
        // Defaulting to live would switch stores that never saved the setting to production on upgrade.
        $this->assertSame('1', (string) $this->defaults()->sandbox_mode);
    }

    public function testPaymentModelIsTheModulesMethod(): void
    {
        $this->assertSame(PaymentMethod::class, (string) $this->defaults()->model);
    }
}
