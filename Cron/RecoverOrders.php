<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Cron;

use Magento\Framework\App\Area;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote\CollectionFactory;
use Magento\Store\Model\App\Emulation;
use PayPossible\PaymentGateway\Model\OrderRecovery;
use Psr\Log\LoggerInterface;

/**
 * Place approved PayPossible orders the webhook didn't deliver, for shoppers who don't come back to the store (#11).
 *
 * Runs every 15 minutes (etc/crontab.xml) over the active quotes bound to a lead in the last WINDOW_DAYS days.
 */
class RecoverOrders
{
    /**
     * How long after the shopper started applying their quote is still checked.
     */
    public const WINDOW_DAYS = 7;

    /**
     * Quotes checked per run, most recently updated first.
     */
    private const BATCH_SIZE = 200;

    /**
     * @var CollectionFactory
     */
    private $quoteCollectionFactory;

    /**
     * @var OrderRecovery
     */
    private $orderRecovery;

    /**
     * @var Emulation
     */
    private $emulation;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param CollectionFactory $quoteCollectionFactory
     * @param OrderRecovery $orderRecovery
     * @param Emulation $emulation
     * @param LoggerInterface $logger
     */
    public function __construct(
        CollectionFactory $quoteCollectionFactory,
        OrderRecovery $orderRecovery,
        Emulation $emulation,
        LoggerInterface $logger
    ) {
        $this->quoteCollectionFactory = $quoteCollectionFactory;
        $this->orderRecovery = $orderRecovery;
        $this->emulation = $emulation;
        $this->logger = $logger;
    }

    /**
     * Recover each recent quote, in its own store.
     *
     * @return void
     */
    public function execute(): void
    {
        // quote.updated_at is stored in UTC.
        $since = gmdate('Y-m-d H:i:s', time() - self::WINDOW_DAYS * 86400);
        $quotes = $this->quoteCollectionFactory->create()
            ->addFieldToFilter('is_active', 1)
            ->addFieldToFilter('paypossible_lead_id', ['notnull' => true])
            ->addFieldToFilter('updated_at', ['gteq' => $since])
            ->setOrder('updated_at', 'DESC')
            ->setPageSize(self::BATCH_SIZE);

        foreach ($quotes->getItems() as $quote) {
            if ($quote instanceof Quote) {
                $this->recoverInStore($quote);
            }
        }
    }

    /**
     * Recover one quote as its own storefront, so the order and its emails get that store's settings.
     *
     * @param Quote $quote
     * @return void
     */
    private function recoverInStore(Quote $quote): void
    {
        $this->emulation->startEnvironmentEmulation((int) $quote->getStoreId(), Area::AREA_FRONTEND);
        try {
            $this->orderRecovery->recover($quote);
        } catch (\Exception $e) {
            $this->logger->error(sprintf(
                'PayPossible recovery for quote %s failed: %s',
                $quote->getId(),
                $e->getMessage()
            ));
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }
}
