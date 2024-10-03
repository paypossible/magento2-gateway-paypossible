<?php

namespace PayPossible\PaymentGateway\Logger;

class Handler extends \Magento\Framework\Logger\Handler\Base
{
    /**
     * Logging level
     * @var int
     */
    protected $loggerType = Logger::INFO;
 
    /**
     * @var string
     */
    protected $fileName = '/var/log/paypossible.log';
}
