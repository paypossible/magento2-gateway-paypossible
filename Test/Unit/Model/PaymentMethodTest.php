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

use Magento\Payment\Model\Checks\CanUseInternal;
use Magento\Quote\Model\Quote;
use PayPossible\PaymentGateway\Model\PaymentMethod;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

class PaymentMethodTest extends TestCase
{
    use TestDoubleTrait;

    public function testMethodIsNotOfferedWhenAnAdminCreatesAnOrder(): void
    {
        // The check Magento's admin order creation applies before listing a payment method.
        $check = new CanUseInternal();

        $this->assertFalse(
            $check->isApplicable($this->newObject(PaymentMethod::class), $this->createStub(Quote::class))
        );
    }

    public function testMethodIsStillOfferedInTheStorefrontCheckout(): void
    {
        $this->assertTrue($this->newObject(PaymentMethod::class)->canUseCheckout());
    }
}
