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

use PayPossible\PaymentGateway\Model\Api\OrderActions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderActionsTest extends TestCase
{
    /**
     * @return array<string,array{array<string,mixed>,bool}>
     */
    public static function resourceProvider(): array
    {
        $url = 'https://app-staging.paypossible.com/api/v1/orders/1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b/ship/';
        return [
            'v1: the action URL' => [['actions' => ['ship' => $url]], true],
            'v1: null' => [['actions' => ['ship' => null]], false],
            'v2: true' => [['actions' => ['ship' => true]], true],
            'v2: false' => [['actions' => ['ship' => false]], false],
            'empty string' => [['actions' => ['ship' => '']], false],
            'action missing' => [['actions' => ['refund' => $url]], false],
            'actions null' => [['actions' => null], false],
            'no actions' => [['id' => 'x'], false],
        ];
    }

    /**
     * @dataProvider resourceProvider
     * @param array<string,mixed> $resource
     * @param bool $allowed
     */
    #[DataProvider('resourceProvider')]
    public function testAllows(array $resource, bool $allowed): void
    {
        $this->assertSame($allowed, (new OrderActions($resource))->allows('ship'));
    }
}
