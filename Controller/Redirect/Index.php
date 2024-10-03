<?php
namespace PayPossible\PaymentGateway\Controller\Redirect;

use Magento\Framework\App\Action\Context;
use Magento\Sales\Model\Order;
use Magento\Framework\Controller\Result\RedirectFactory;

class Index extends \Magento\Framework\App\Action\Action
{
    /**
     * @var Order $order
     */
    protected $order;

    /**
     * @var RedirectFactory $redirectFactory
     */
    protected $redirectFactory;

    /**
     * Construct the action
     *
     * @param Context $context
     * @param Order $order
     * @param RedirectFactory $redirectFactory
     */
    public function __construct(
        Context $context,
        Order $order,
        RedirectFactory $redirectFactory
    ) {
        $this->order = $order;
        $this->redirectFactory = $redirectFactory;
        parent::__construct($context);
    }

    /**
     * Execute the action
     */
    public function execute()
    {
        // You can check the transaction status here
        $orderId = $this->getRequest()->getParam('order_id');
        $order = $this->order->loadByIncrementId($orderId);
        
        if ($order->getId()) {
            $order->setStatus(Order::STATE_PROCESSING);
            $order->save();

            // Redirect to success page
            $resultRedirect = $this->redirectFactory->create();
            $resultRedirect->setPath('checkout/onepage/success');
            return $resultRedirect;
        }

        // Redirect to cart if the order is invalid
        $resultRedirect = $this->redirectFactory->create();
        $resultRedirect->setPath('checkout/cart');
        return $resultRedirect;
    }
}