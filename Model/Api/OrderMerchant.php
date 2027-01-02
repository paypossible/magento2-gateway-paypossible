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
 * Whether a PayPossible order belongs to the configured merchant (#64).
 *
 * The Merchant ID setting holds what PayPossible calls the merchant's code: v1 addresses merchants by it
 * (merchants/<code>/), and GetCart builds the lead's merchant URL from it. An API order's merchant has that code and,
 * separately, a UUID id. Either identifies the same merchant, so both are accepted.
 */
class OrderMerchant
{
    /**
     * @var array<string,mixed>
     */
    private $merchant;

    /**
     * @param array<string,mixed> $apiOrder The response of GET orders/:id/
     */
    public function __construct(array $apiOrder)
    {
        $this->merchant = is_array($apiOrder['merchant'] ?? null) ? $apiOrder['merchant'] : [];
    }

    /**
     * Whether the order's merchant is the one with this code or id.
     *
     * @param string $merchantId The Merchant ID setting
     * @return bool
     */
    public function is(string $merchantId): bool
    {
        if ($merchantId === '') {
            return false;
        }
        foreach (['code', 'id'] as $field) {
            $value = $this->merchant[$field] ?? null;
            if (is_scalar($value) && (string) $value === $merchantId) {
                return true;
            }
        }
        return false;
    }
}
