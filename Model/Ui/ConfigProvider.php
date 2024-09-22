<?php
namespace PayPossible\PaymentGateway\Model\Ui;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Payment\Helper\Data as PaymentHelper;

class ConfigProvider implements ConfigProviderInterface
{
    protected $storeManager;
    protected $methodCode = 'paypossible_gateway';
    protected $paymentHelper;

    public function __construct(
        StoreManagerInterface $storeManager,
        PaymentHelper $paymentHelper
    ) {
        $this->storeManager = $storeManager;
        $this->paymentHelper = $paymentHelper;
    }

    public function getConfig()
    {
        $paymentMethodInstance = $this->paymentHelper->getMethodInstance($this->methodCode);
        
        return [
            'payment' => [
                'paypossible' => [
                    'redirectUrl' => 'https://your-magento-site.com/paypossible/redirect'
                ]
            ]
        ];
    }
}