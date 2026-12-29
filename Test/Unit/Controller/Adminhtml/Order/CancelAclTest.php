<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Controller\Adminhtml\Order;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Sales\Controller\Adminhtml\Order\Cancel as CoreCancel;
use PayPossible\PaymentGateway\Controller\Adminhtml\Order\Cancel;
use PayPossible\PaymentGateway\Test\Unit\TestDoubleTrait;
use PHPUnit\Framework\TestCase;

/**
 * The module's Cancel replaces core's (etc/di.xml), so it must enforce the same access rules.
 */
class CancelAclTest extends TestCase
{
    use TestDoubleTrait;

    public function testRoleWithoutCancelPermissionIsDenied(): void
    {
        // A role that may view orders (Magento_Sales::sales_order) but not cancel them.
        $this->assertFalse($this->isAllowedFor(['Magento_Sales::sales_order']));
    }

    public function testRoleWithCancelPermissionIsAllowed(): void
    {
        $this->assertTrue($this->isAllowedFor(['Magento_Sales::sales_order', 'Magento_Sales::cancel']));
    }

    public function testChecksTheSameAclResourceAsCoreCancel(): void
    {
        $this->assertSame(CoreCancel::ADMIN_RESOURCE, Cancel::ADMIN_RESOURCE);
    }

    public function testAcceptsOnlyPostLikeCoreCancel(): void
    {
        $this->assertInstanceOf(HttpPostActionInterface::class, $this->createController([]));
    }

    /**
     * Whether the controller's ACL check passes for an admin role granted $resources.
     *
     * @param string[] $resources
     * @return bool
     */
    private function isAllowedFor(array $resources): bool
    {
        $controller = $this->createController($resources);

        return (new \ReflectionMethod($controller, '_isAllowed'))->invoke($controller);
    }

    /**
     * The controller, for an admin role granted $resources.
     *
     * @param string[] $resources
     * @return Cancel
     */
    private function createController(array $resources): Cancel
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            fn (string $resource) => in_array($resource, $resources, true)
        );

        return $this->newObject(Cancel::class, [
            'context' => $this->newObject(Context::class, ['authorization' => $authorization]),
        ]);
    }
}
