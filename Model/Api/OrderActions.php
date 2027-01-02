<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Model\Api;

/**
 * What PayPossible allows now on a resource, from its `actions` (#65).
 *
 * In v1, each action is the URL to perform it when it's allowed, and null when it isn't. v2 uses booleans, so true
 * is accepted as allowed too. Anything else, including a missing action or no `actions`, is not allowed.
 */
class OrderActions
{
    /**
     * @var array<string,mixed>
     */
    private $actions;

    /**
     * @param array<string,mixed> $resource An API resource, e.g. the response of GET orders/:id/
     */
    public function __construct(array $resource)
    {
        $this->actions = is_array($resource['actions'] ?? null) ? $resource['actions'] : [];
    }

    /**
     * Whether PayPossible allows the action now.
     *
     * @param string $action E.g. ship, refund, cancel
     * @return bool
     */
    public function allows(string $action): bool
    {
        $value = $this->actions[$action] ?? null;
        return $value === true || (is_string($value) && $value !== '');
    }
}
