<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Plugin;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Sales\Api\Data\CreditmemoInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\RefundAdapterInterface;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\Api\OrderActions;
use PayPossible\PaymentGateway\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Lets a credit memo on a PayPossible order through only when PayPossible can refund it.
 *
 * PayPossible refunds an order once and in full, and Observer\ProcessCreditMemoAfter asks it to as soon as a credit
 * memo is saved. So a partial or repeat credit memo would refund the whole order at PayPossible. This runs before
 * Magento applies the refund to the order or saves anything, on every core refund path (admin credit memos and the
 * creditmemo, order and invoice refund APIs), and refuses the credit memo unless it is the order's first refund, it
 * refunds everything paid, and PayPossible reports the order as refundable.
 */
class RefundAdapterPlugin
{
    /**
     * @var Client
     */
    private $client;

    /**
     * @var PriceCurrencyInterface
     */
    private $priceCurrency;

    /**
     * @var ManagerInterface
     */
    private $messageManager;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param Client $client
     * @param PriceCurrencyInterface $priceCurrency
     * @param ManagerInterface $messageManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        Client $client,
        PriceCurrencyInterface $priceCurrency,
        ManagerInterface $messageManager,
        LoggerInterface $logger
    ) {
        $this->client = $client;
        $this->priceCurrency = $priceCurrency;
        $this->messageManager = $messageManager;
        $this->logger = $logger;
    }

    /**
     * Refuse the refund of a PayPossible order unless it is a full, first refund that PayPossible allows.
     *
     * @param RefundAdapterInterface $subject
     * @param CreditmemoInterface $creditmemo
     * @param OrderInterface $order
     * @param bool $isOnline
     * @return null The arguments are unchanged
     * @throws LocalizedException When the credit memo must not be saved
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function beforeRefund(
        RefundAdapterInterface $subject,
        CreditmemoInterface $creditmemo,
        OrderInterface $order,
        $isOnline = false
    ) {
        $paypossibleOrderId = $order instanceof DataObject
            ? (string) $order->getData(OrderRepositoryPlugin::FIELD_NAME)
            : '';
        if ($paypossibleOrderId === '') {
            return null;
        }

        // Amounts as core's CreditmemoService::validateForRefund() compares them: base currency, rounded.
        if ($this->priceCurrency->round((float) $order->getBaseTotalRefunded()) > 0) {
            throw new LocalizedException(__(
                'This PayPossible order has already been refunded. PayPossible refunds an order once, in full.'
            ));
        }
        $refund = $this->priceCurrency->round((float) $creditmemo->getBaseGrandTotal());
        $paid = $this->priceCurrency->round((float) $order->getBaseTotalPaid());
        if (abs($refund - $paid) >= 0.005) {
            throw new LocalizedException(__(
                'PayPossible orders can only be refunded in full. This credit memo refunds %1 of the %2 paid. '
                . 'Refund every item and all shipping, with no adjustment fee.',
                $this->formatBaseAmount($order, $refund),
                $this->formatBaseAmount($order, $paid)
            ));
        }

        $this->assertPayPossibleAllowsRefund($paypossibleOrderId, Config::storeIdOf($order));
        return null;
    }

    /**
     * Format an amount in the order's base currency, as core's refund messages do.
     *
     * @param OrderInterface $order
     * @param float $amount
     * @return string
     */
    private function formatBaseAmount(OrderInterface $order, float $amount): string
    {
        // getBaseCurrency() is on the Order model, not OrderInterface.
        $currency = method_exists($order, 'getBaseCurrency') ? $order->getBaseCurrency() : null;
        return $currency ? $currency->formatTxt($amount) : sprintf('%.2f', $amount);
    }

    /**
     * Ask PayPossible whether the order can be refunded now.
     *
     * @param string $paypossibleOrderId
     * @param int|null $storeId The order's store, whose merchant credentials to ask with
     * @return void
     * @throws LocalizedException When PayPossible doesn't allow the refund, or can't be asked
     */
    private function assertPayPossibleAllowsRefund(string $paypossibleOrderId, ?int $storeId): void
    {
        try {
            $paypossibleOrder = $this->client->getOrder($paypossibleOrderId, $storeId);
        } catch (\InvalidArgumentException $e) {
            // Nothing PayPossible could hold, e.g. an id stored by a forged callback: don't trap the order unrefunded.
            $this->messageManager->addWarningMessage(__(
                'The stored PayPossible order id is not valid, so the refund could not be checked with PayPossible.'
            ));
            return;
        } catch (ApiException $e) {
            if ($e->getHttpStatus() === 404) {
                $this->messageManager->addWarningMessage(__(
                    'PayPossible has no order %1, so the refund could not be checked with PayPossible.',
                    $paypossibleOrderId
                ));
                return;
            }
            $this->logger->error(sprintf(
                'PayPossible order %s refund check failed: %s %s',
                $paypossibleOrderId,
                $e->getMessage(),
                $e->getResponseBody()
            ));
            throw new LocalizedException(__(
                'PayPossible could not confirm the refund, so the credit memo was not saved: %1',
                $e->getDetail() ?? $e->getMessage()
            ));
        }

        if (!(new OrderActions($paypossibleOrder))->allows('refund')) {
            throw new LocalizedException(__(
                'PayPossible does not allow a refund of this order (status "%1"), so the credit memo was not saved.',
                $paypossibleOrder['status'] ?? ''
            ));
        }
    }
}
