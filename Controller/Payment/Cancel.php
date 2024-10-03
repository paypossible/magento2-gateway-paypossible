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

class Cancel extends Action implements CsrfAwareActionInterface
{
    /**
     * @var array
     */
    protected $_publicActions = ['cancel'];

    /**
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var \Magento\Sales\Model\OrderFactory
     */
    protected $orderFactory;

    /**
     * @var \Magento\Framework\Message\ManagerInterface
     */
    protected $_messageManager;

    /**
     * @var \Magento\Framework\Message\ManagerInterface
     */
    protected $onePage;

    protected $logger;
    
    /**
     * __construct
     *
     * @param Context $context
     * @param \Magento\Checkout\Model\Type\Onepage $onePage
     * @param \Magento\Sales\Model\OrderFactory $orderFactory
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     * @param \Magento\Framework\Message\ManagerInterface $messageManager
     * @param \PayPossible\PaymentGateway\Logger\Logger $logger
     */
    public function __construct(
        Context $context,
        \Magento\Checkout\Model\Type\Onepage $onePage,
        \Magento\Sales\Model\OrderFactory $orderFactory,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Magento\Framework\Message\ManagerInterface $messageManager,
        \PayPossible\PaymentGateway\Logger\Logger $logger
    ) {
        $this->orderFactory = $orderFactory;
        $this->onePage = $onePage;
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
            $params = $this->getRequest()->getParams();
            $this->logger->info('paramData cancel '.json_encode($paramData));
            $orderId = $this->onePage->getCheckout()->getLastOrderId();
            $order = $this->orderFactory->create()->load($orderId);
            $orderState = Order::STATE_PENDING_PAYMENT;
            $order->setState($orderState)->setStatus(Order::STATE_PENDING_PAYMENT);
            $order->save();
            return $this->resultRedirectFactory->create()->setPath('checkout/onepage/failure', ['_current' => true]);
        } catch (\Exception $e) {
            $this->logger->info('cancel exception '.$e->getMessage());
            $this->_messageManager->addError($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('checkout/onepage/failure', ['_current' => true]);
        }
    }
}
