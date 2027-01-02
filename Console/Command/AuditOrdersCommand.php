<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Console\Command;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use PayPossible\PaymentGateway\Model\OrderAuditor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento paypossible:audit-orders
 *
 * Lists Magento orders whose PayPossible order doesn't hold up against the API. Read-only.
 */
class AuditOrdersCommand extends Command
{
    /**
     * @var OrderAuditor
     */
    private $auditor;

    /**
     * @var CollectionFactory
     */
    private $orderCollectionFactory;

    /**
     * @var State
     */
    private $appState;

    /**
     * @param OrderAuditor $auditor
     * @param CollectionFactory $orderCollectionFactory
     * @param State $appState
     */
    public function __construct(OrderAuditor $auditor, CollectionFactory $orderCollectionFactory, State $appState)
    {
        $this->auditor = $auditor;
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->appState = $appState;
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('paypossible:audit-orders')
            ->setDescription(
                'Check orders with a PayPossible order id against the PayPossible API and list suspicious ones'
            );
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->appState->setAreaCode(Area::AREA_ADMINHTML);
        } catch (LocalizedException $e) {
            // Area already set.
            unset($e);
        }

        /** @var \Magento\Sales\Model\Order[] $orders */
        $orders = array_values($this->orderCollectionFactory->create()
            ->addFieldToFilter('paypossible_order_id', ['notnull' => true])
            ->addFieldToFilter('paypossible_order_id', ['neq' => ''])
            ->getItems());
        $findings = $this->auditor->audit($orders);

        if (!$findings) {
            $output->writeln(sprintf('<info>%d orders checked, none flagged.</info>', count($orders)));
            return Command::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['Order #', 'PayPossible order id', 'PayPossible status', 'Problems']);
        foreach ($findings as $finding) {
            $table->addRow([
                $finding['order'],
                $finding['paypossible_order_id'],
                $finding['status'] ?? '-',
                implode("\n", $finding['problems']),
            ]);
        }
        $table->render();
        $output->writeln(sprintf(
            '<error>%d of %d orders flagged. Review them before shipping; do not rely on them as paid.</error>',
            count($findings),
            count($orders)
        ));
        return Command::FAILURE;
    }
}
