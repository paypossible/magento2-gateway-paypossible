<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */
namespace PayPossible\PaymentGateway\Controller\Adminhtml\Order;

use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Response\Http\FileFactory;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Registry;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\View\Result\LayoutFactory;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\InputException;
use Psr\Log\LoggerInterface;

class Cancel extends \Magento\Sales\Controller\Adminhtml\Order
{
    /**
     * @var \Magento\Framework\HTTP\Client\Curl
     */
    protected $curl;

    /**
     * @var \PayPossible\PaymentGateway\Helper\Data
     */
    protected $helper;

    /**
     * @param Action\Context $context
     * @param Registry $coreRegistry
     * @param FileFactory $fileFactory
     * @param InlineInterface $translateInline
     * @param PageFactory $resultPageFactory
     * @param JsonFactory $resultJsonFactory
     * @param LayoutFactory $resultLayoutFactory
     * @param RawFactory $resultRawFactory
     * @param OrderManagementInterface $orderManagement
     * @param OrderRepositoryInterface $orderRepository
     * @param LoggerInterface $logger
     * @param \Magento\Framework\HTTP\Client\Curl $curl
     * @param \PayPossible\PaymentGateway\Helper\Data $helper
     */
    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        Registry $coreRegistry,
        FileFactory $fileFactory,
        InlineInterface $translateInline,
        PageFactory $resultPageFactory,
        JsonFactory $resultJsonFactory,
        LayoutFactory $resultLayoutFactory,
        RawFactory $resultRawFactory,
        OrderManagementInterface $orderManagement,
        OrderRepositoryInterface $orderRepository,
        LoggerInterface $logger,
        \Magento\Framework\HTTP\Client\Curl $curl,
        \PayPossible\PaymentGateway\Helper\Data $helper
    ) {
        $this->curl = $curl;
        $this->helper = $helper;
        parent::__construct(
            $context,
            $coreRegistry,
            $fileFactory,
            $translateInline,
            $resultPageFactory,
            $resultJsonFactory,
            $resultLayoutFactory,
            $resultRawFactory,
            $orderManagement,
            $orderRepository,
            $logger
        );
    }

    /**
     * Cancel order
     *
     * @return \Magento\Backend\Model\View\Result\Redirect
     */
    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        if (!$this->isValidPostRequest()) {
            $this->messageManager->addErrorMessage(__('You have not canceled the item.'));
            return $resultRedirect->setPath('sales/*/');
        }
        $order = $this->_initOrder();
        $paypossibleOrderId = $order->getPaypossibleOrderId();
        if ($paypossibleOrderId) {
            $email = $order->getBillingAddress()->getEmail();
            $merchantToken = $this->helper->getConfigValue('merchant_token');
            $merchantId = $this->helper->getConfigValue('merchant_id');
            $merchantName = $this->helper->getConfigValue('merchant_name');
            $merchantAddress = $this->helper->getConfigValue('merchant_address');
            $merchantCity = $this->helper->getConfigValue('merchant_city');
            $merchantState = $this->helper->getConfigValue('merchant_state');
            $merchantEmail = $this->helper->getConfigValue('merchant_email');
            $merchantPhone = $this->helper->getConfigValue('merchant_phone');
            $merchantPostalCode = $this->helper->getConfigValue('merchant_postal_code');
            $lineItems = [];
            foreach ($order->getAllVisibleItems() as $item) {
                $itemQty = (int) $item->getQty();
                $lineItems[] = [
                    "description" => $item->getDescription() ?? $item->getName(),
                    "quantity" => $itemQty,
                    "price" => $item->getPrice(),
                    "sku" =>  $item->getSku()
                ];
            }
            $request = [
                'user' => [
                    'first_name' => $order->getCustomerFirstname(),
                    'last_name' => $order->getCustomerLastname(),
                    'email' => $email
                ],
                'merchant' => [
                    "name" => $merchantName,
                    'code' => $merchantId,
                    'address' => [
                        'street1' => $merchantAddress,
                        'city' => $merchantCity,
                        'state' => $merchantState,
                        'zip' => $merchantPostalCode,
                    ],
                    "email" => [
                        "email" => $merchantEmail
                    ],
                    "phone" => [
                        "number" => $merchantPhone,
                        "primary" => true,
                    ]
                ],
                'lead' => [
                    "amount" => $order->getGrandTotal(),
                    "status" => 'initial',
                ],
                'items' => $lineItems,
            ];
            $getUrl = $this->helper->getApiUrl();
            $apiUrl = "https://$getUrl/api/v1/orders/$paypossibleOrderId/cancel/";
            $this->curl->setOption(CURLOPT_RETURNTRANSFER, true);
            $this->curl->setOption(CURLOPT_ENCODING, '');
            $this->curl->setOption(CURLOPT_MAXREDIRS, '10');
            $this->curl->setOption(CURLOPT_TIMEOUT, 0);
            $this->curl->setOption(CURLOPT_FOLLOWLOCATION, true);
            $this->curl->setOption(CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
            $this->curl->setOption(CURLOPT_CUSTOMREQUEST, 'POST');
            $this->curl->setOption(CURLOPT_POST, true);
            $this->curl->addHeader("Content-Type", "application/json");
            $this->curl->addHeader("accept", "application/json");
            $this->curl->addHeader("Authorization", "Token ".$merchantToken);
            $this->curl->post($apiUrl, json_encode($request));
            $jsonResponse = $this->curl->getBody();
            $this->logger->info("jsonResponse => ". $jsonResponse);
            $response = json_decode($jsonResponse, true);
            if (isset($response['detail'])) {
                $this->messageManager->addError(__($response['detail']));
                return $resultRedirect->setPath('sales/order/view', ['order_id' => $order->getId()]);
            }
        }
        if ($order) {
            try {
                $this->orderManagement->cancel($order->getEntityId());
                $this->messageManager->addSuccessMessage(__('You canceled the order.'));
            } catch (\Magento\Framework\Exception\LocalizedException $e) {
                $this->messageManager->addErrorMessage($e->getMessage());
            } catch (\Exception $e) {
                $this->messageManager->addErrorMessage(__('You have not canceled the item.'));
                $this->_objectManager->get(\Psr\Log\LoggerInterface::class)->critical($e);
            }
            return $resultRedirect->setPath('sales/order/view', ['order_id' => $order->getId()]);
        }
        return $resultRedirect->setPath('sales/*/');
    }
}
