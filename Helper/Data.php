<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */
namespace PayPossible\PaymentGateway\Helper;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Customer\Model\Session;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;

class Data extends \Magento\Framework\App\Helper\AbstractHelper
{
    public const METHOD_CODE = \PayPossible\PaymentGateway\Model\PaymentMethod::METHOD_CODE;

    /**
     * @var \Magento\Customer\Model\Session
     */
    protected $_customerSession;

    /**
     * @var \Magento\Framework\Data\Form\FormKey\Validator
     */
    protected $_formKeyValidator;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $_storeManager;

    /**
     * @var \Magento\Framework\Locale\Resolver
     */
    protected $_resolver;

    /**
     * @var \Magento\Framework\View\Element\Template
     */
    protected $template;

    /**
     * @var \PayPossible\PaymentGateway\Model\PaymentMethod
     */
    protected $_paymentMethod;

    /**
     * @var \Magento\Framework\Encryption\EncryptorInterface
     */
    protected $_encryptor;

    /**
     * @var \Magento\Framework\HTTP\Client\Curl
     */
    protected $_curl;

    /**
     * __construct
     *
     * @param Session $customerSession
     * @param \Magento\Framework\App\Helper\Context $context
     * @param FormKeyValidator $formKeyValidator
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     * @param \Magento\Framework\View\Element\Template $template
     * @param \Magento\Framework\Locale\Resolver $resolver
     * @param \PayPossible\PaymentGateway\Model\PaymentMethod $paymentMethod
     * @param \Magento\Framework\Encryption\EncryptorInterface $encryptor
     * @param \Magento\Framework\HTTP\Client\Curl $curl
     */
    public function __construct(
        Session $customerSession,
        \Magento\Framework\App\Helper\Context $context,
        FormKeyValidator $formKeyValidator,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \Magento\Framework\View\Element\Template $template,
        \Magento\Framework\Locale\Resolver $resolver,
        \PayPossible\PaymentGateway\Model\PaymentMethod $paymentMethod,
        \Magento\Framework\Encryption\EncryptorInterface $encryptor,
        \Magento\Framework\HTTP\Client\Curl $curl
    ) {
        $this->_customerSession = $customerSession;
        $this->_formKeyValidator = $formKeyValidator;
        $this->_storeManager = $storeManager;
        $this->template =  $template;
        $this->_resolver =  $resolver;
        $this->_paymentMethod = $paymentMethod;
        $this->_encryptor = $encryptor;
        $this->_curl = $curl;
        parent::__construct($context);
    }

    /**
     * Get a payment/paypossible/* config value for the current store. The merchant id and token are decrypted.
     *
     * @param string|false $field Field name under payment/paypossible
     * @return mixed The config value, or null when no field is given
     */
    public function getConfigValue($field = false)
    {
        if ($field) {
            if ($field == 'merchant_token' || $field == 'merchant_id') {
                return $this->_encryptor->decrypt($this->scopeConfig
                  ->getValue(
                      'payment/'.self::METHOD_CODE.'/'.$field,
                      \Magento\Store\Model\ScopeInterface::SCOPE_STORE
                  ));
            } else {
                return $this->scopeConfig
                  ->getValue(
                      'payment/'.self::METHOD_CODE.'/'.$field,
                      \Magento\Store\Model\ScopeInterface::SCOPE_STORE
                  );
            }
        } else {
            return null;
        }
    }

    /**
     * Get the PayPossible host for the configured mode: the test domain in test mode, else the live domain.
     *
     * @return string|null
     */
    public function getApiUrl()
    {
        $sandbox = $this->getConfigValue('sandbox_mode');
        if ($sandbox) {
            $apiUrl = $this->getConfigValue('sandbox_domain');
        } else {
            $apiUrl = $this->getConfigValue('production_domain');
        }
        return $apiUrl;
    }

    /**
     * GetIsActive check if payment method active.
     *
     * @return bool
     */
    public function getIsActive()
    {
        return (bool) $this->getConfigValue('active');
    }

    /**
     * GetLocaleFromConfiguration get the current set locale code from configuration.
     *
     * @return String
     */
    public function getLocaleFromConfiguration()
    {
        return $this->_resolver->getLocale();
    }
}
