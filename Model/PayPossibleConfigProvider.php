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

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\Escaper;
use Magento\Payment\Helper\Data as PaymentHelper;

class PayPossibleConfigProvider implements ConfigProviderInterface
{
    /**
     * @var string[]
     */
    protected $_methodCode = PaymentMethod::METHOD_CODE;

    /**
     * @var Magento\Payment\Helper\Data
     */
    protected $_method;

    /**
     * @var \PayPossible\PaymentGateway\Helper\Data
     */
    protected $_helper;

    /**
     * @var \Magento\Framework\UrlInterface
     */
    protected $_urlBuilder;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $_storeManager;

    /**
     * @var \Magento\Framework\View\Element\Template
     */
    protected $template;

    /**
     * @var \Magento\Framework\Session\SessionManagerInterface
     */
    protected $_session;

    /**
     * @var \Magento\Framework\Json\Helper\Data
     */
    protected $_jsonHelper;

     /**
      * @var \Magento\Framework\View\Asset\Repository
      */
    protected $assetRepo;

    /**
     * @var \Magento\Framework\Filesystem\Driver\File
     */
    protected $fileDriver;

    /**
     * @var \Magento\Framework\App\RequestInterface
     */
    protected $request;

    /**
     * @param PaymentHelper $paymentHelper
     * @param \PayPossible\PaymentGateway\Helper\Data $helper
     * @param \Magento\Framework\UrlInterface $urlBuilder
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     * @param \Magento\Framework\View\Element\Template $template
     * @param \Magento\Framework\Session\SessionManagerInterface $session
     * @param \Magento\Framework\View\Asset\Repository $assetRepo
     * @param \Magento\Framework\Filesystem\Driver\File $fileDriver
     * @param \Magento\Framework\App\RequestInterface $request
     */
    public function __construct(
        PaymentHelper $paymentHelper,
        \PayPossible\PaymentGateway\Helper\Data $helper,
        \Magento\Framework\UrlInterface $urlBuilder,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \Magento\Framework\View\Element\Template $template,
        \Magento\Framework\Session\SessionManagerInterface $session,
        \Magento\Framework\View\Asset\Repository $assetRepo,
        \Magento\Framework\Filesystem\Driver\File $fileDriver,
        \Magento\Framework\App\RequestInterface $request
    ) {
        $this->_method = $paymentHelper->getMethodInstance($this->_methodCode);  //it seems no needed. so query
        $this->_helper = $helper;
        $this->_urlBuilder = $urlBuilder;
        $this->_storeManager = $storeManager;
        $this->template = $template;
        $this->_session = $session;
        $this->assetRepo = $assetRepo;
        $this->fileDriver = $fileDriver;
        $this->request = $request;
    }

    /**
     * GetConfig function to return cofig data to payment renderer.
     *
     * @return []
     */
    public function getConfig()
    {
        if (!$this->_helper->getIsActive()) {
            return [];
        }

        /**
         * $config array to pass config data to payment renderer component.
         *
         * @var array
         */
        $config = [
            'payment' => [
                \PayPossible\PaymentGateway\Model\PaymentMethod::METHOD_CODE => [
                    'merchant_token' => $this->_helper->getConfigValue('merchant_token'),
                    'merchant_id' => $this->_helper->getConfigValue('merchant_id'),
                    'payment_action' => $this->_helper->getApiUrl(),
                    'method' => $this->_methodCode,
                    "get_cart_url" => $this->_urlBuilder->getUrl("paypossible/payment/getCart")
                ],
            ],
        ];
        return $config;
    }
}
