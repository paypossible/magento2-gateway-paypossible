<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The payment/paypossible/* settings, for a given store.
 *
 * The settings are website-scoped, so a store with several websites can have several PayPossible merchants. The
 * storefront can read the current store, but the admin and the CLI never switch to an order's store: anything done
 * for an order must pass that order's store id (see storeIdOf()), or it gets the default website's credentials.
 */
class Config
{
    private const PATH_PREFIX = 'payment/' . PaymentMethod::METHOD_CODE . '/';

    /**
     * Fields stored encrypted (backend_model Encrypted in etc/adminhtml/system.xml).
     */
    private const ENCRYPTED_FIELDS = ['merchant_id', 'merchant_token'];

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     */
    public function __construct(ScopeConfigInterface $scopeConfig, EncryptorInterface $encryptor)
    {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
    }

    /**
     * Read a payment/paypossible/* setting. The merchant id and token are decrypted.
     *
     * @param string $field Field name under payment/paypossible
     * @param int|null $storeId The store to read for; null for the current store
     * @return mixed
     */
    public function getValue(string $field, ?int $storeId = null)
    {
        $value = $this->scopeConfig->getValue(self::PATH_PREFIX . $field, ScopeInterface::SCOPE_STORE, $storeId);
        if (in_array($field, self::ENCRYPTED_FIELDS, true)) {
            return $this->encryptor->decrypt((string) $value);
        }
        return $value;
    }

    /**
     * Whether the payment method is enabled.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isActive(?int $storeId = null): bool
    {
        return (bool) $this->getValue('active', $storeId);
    }

    /**
     * The PayPossible host: the test domain in test mode, else the live domain.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getApiHost(?int $storeId = null): string
    {
        $field = $this->getValue('sandbox_mode', $storeId) ? 'sandbox_domain' : 'production_domain';
        return (string) $this->getValue($field, $storeId);
    }

    /**
     * The merchant id.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getMerchantId(?int $storeId = null): string
    {
        return (string) $this->getValue('merchant_id', $storeId);
    }

    /**
     * The merchant API token.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getMerchantToken(?int $storeId = null): string
    {
        return (string) $this->getValue('merchant_token', $storeId);
    }

    /**
     * The store an order was placed in, to read its settings with.
     *
     * Null when the order has no store (its store was deleted): that reads the current store, as before. Casting null
     * to int would read store 0, the admin scope, instead.
     *
     * Static because it only converts the order's field and has nothing a plugin would need to intercept, so the
     * order-action callers don't each need a Config injected just for this.
     *
     * @param OrderInterface $order
     * @return int|null
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- A pure conversion; see above.
    public static function storeIdOf(OrderInterface $order): ?int
    {
        $storeId = $order->getStoreId();
        return $storeId === null ? null : (int) $storeId;
    }
}
