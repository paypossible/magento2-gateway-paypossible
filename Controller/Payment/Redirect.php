<?php

namespace PayPossible\PaymentGateway\Controller\Payment;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\View\Result\PageFactory;
use Magento\Customer\Model\Session;
use Magento\Sales\Model\Order;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;

class Redirect extends Action implements CsrfAwareActionInterface
{
    /**
     * @var array
     */
    protected $_publicActions = ['redirect'];

    /**
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var \Magento\Framework\Message\ManagerInterface
     */
    protected $_messageManager;

    /**
     * @var \PayPossible\PaymentGateway\Logger\Logger
     */
    protected $logger;
    
    /**
     * __construct
     *
     * @param Context $context
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     * @param \Magento\Framework\Message\ManagerInterface $messageManager
     * @param \PayPossible\PaymentGateway\Logger\Logger $logger
     */
    public function __construct(
        Context $context,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Magento\Framework\Message\ManagerInterface $messageManager,
        \PayPossible\PaymentGateway\Logger\Logger $logger
    ) {
        $this->scopeConfig = $scopeConfig;
        parent::__construct($context);
        $this->_messageManager = $messageManager;
        $this->logger = $logger;

    }

    /**
     * Get csrf validation exception
     *
     * @param RequestInterface $request
     * @return bool
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Csrf validation
     *
     * @param RequestInterface $request
     * @return bool
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /**
     * Handle payment failure
     */
    public function execute()
    {
        try {
            $paramData = $this->getRequest()->getParams();
            $this->logger->info('paramData redirect exception '.json_encode($paramData));
            $payload = $this->getRequest()->getContent();
            $this->logger->info('paramData redirect payload '.json_encode($payload));
            return $this->resultRedirectFactory->create()->setPath('checkout/cart', ['_current' => true]);
        } catch (\Exception $e) {
            $this->logger->info('cancel redirect exception '.$e->getMessage());
            $this->_messageManager->addError($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('checkout/cart', ['_current' => true]);
        }
    }
}
