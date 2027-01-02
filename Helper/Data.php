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
use PayPossible\PaymentGateway\Model\Config;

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
     * @var Config
     */
    private $config;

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
     * @param Config $config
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
        \Magento\Framework\HTTP\Client\Curl $curl,
        Config $config
    ) {
        $this->_customerSession = $customerSession;
        $this->_formKeyValidator = $formKeyValidator;
        $this->_storeManager = $storeManager;
        $this->template =  $template;
        $this->_resolver =  $resolver;
        $this->_paymentMethod = $paymentMethod;
        $this->_encryptor = $encryptor;
        $this->_curl = $curl;
        $this->config = $config;
        parent::__construct($context);
    }

    /**
     * Get a payment/paypossible/* config value for the current store. The merchant id and token are decrypted.
     *
     * For an order's settings, use Model\Config with the order's store instead.
     *
     * @param string|false $field Field name under payment/paypossible
     * @return mixed The config value, or null when no field is given
     */
    public function getConfigValue($field = false)
    {
        return $field ? $this->config->getValue($field) : null;
    }

    /**
     * Get the PayPossible host for the current store: the test domain in test mode, else the live domain.
     *
     * @return string
     */
    public function getApiUrl()
    {
        return $this->config->getApiHost();
    }

    /**
     * Whether the payment method is enabled for the current store.
     *
     * @return bool
     */
    public function getIsActive()
    {
        return $this->config->isActive();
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
