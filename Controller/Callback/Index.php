<?php
namespace PayPossible\PaymentGateway\Controller\Callback;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Psr\Log\LoggerInterface;

class Index extends Action
{
    /**
     * @var Order
     */
    protected $order;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var OrderSender
     */
    protected $orderSender;

    /**
     * Constructor for action
     *
     * @param Context $context
     * @param Order $order
     * @param OrderSender $orderSender
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        Order $order,
        OrderSender $orderSender,
        LoggerInterface $logger
    ) {
        $this->order = $order;
        $this->logger = $logger;
        $this->orderSender = $orderSender;
        parent::__construct($context);
    }

    /**
     * Execute the action
     */
    public function execute()
    {
        // Get the JSON payload sent by PayPossible
        $payload = $this->getRequest()->getContent();
        $data = json_decode($payload, true);

        if (isset($data['order_id']) && isset($data['paypossible_id'])) {
            $orderId = $data['order_id'];
            $paypossibleId = $data['paypossible_id'];  // The ID from PayPossible

            try {
                // Load the order by increment ID (Magento's order number)
                $order = $this->order->loadByIncrementId($orderId);

                if ($order->getId()) {
                    // Associate the PayPossible ID with the payment
                    $payment = $order->getPayment();
                    $payment->setAdditionalInformation('paypossible_id', $paypossibleId);
                    $payment->save();

                    // Update order status based on PayPossible's response
                    if ($data['status'] == 'approved') {
                        // Set the order to processing and notify the customer
                        $order->setState(Order::STATE_PROCESSING)
                              ->setStatus(Order::STATE_PROCESSING);
                        $order->save();

                        // Send an order confirmation email to the customer
                        if (!$order->getEmailSent()) {
                            $this->orderSender->send($order);
                            $order->addStatusHistoryComment(__('Order confirmation email sent.'));
                        }

                        $this->logger->info("Order {$orderId} successfully processed via PayPossible, PayPossible ID: {$paypossibleId}.");
                    } elseif ($data['status'] == 'failed') {
                        // If the payment failed, set the order to "canceled"
                        $order->cancel();
                        $order->addStatusHistoryComment(__('Order canceled due to payment failure.'));
                        $order->save();

                        $this->logger->info("Order {$orderId} failed and was canceled via PayPossible, PayPossible ID: {$paypossibleId}.");
                    }

                    // Send a success response to PayPossible
                    $resultJson = $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_JSON);
                    return $resultJson->setData(['success' => true]);

                } else {
                    // Log if the order is not found
                    $this->logger->error("Order {$orderId} not found.");
                    $resultJson = $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_JSON);
                    return $resultJson->setData(['error' => 'Order not found']);
                }
            } catch (\Exception $e) {
                // Log any errors
                $this->logger->error("Error processing callback for Order {$orderId}: " . $e->getMessage());
                $resultJson = $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_JSON);
                return $resultJson->setData(['error' => 'Internal error']);
            }
        } else {
            // If the order_id or paypossible_id is not provided in the payload
            $this->logger->error("Invalid callback received, missing order_id or paypossible_id.");
            $resultJson = $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_JSON);
            return $resultJson->setData(['error' => 'Missing order_id or paypossible_id']);
        }
    }
}
