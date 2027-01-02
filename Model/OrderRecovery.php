<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Model;

use Magento\Quote\Model\Quote;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use Psr\Log\LoggerInterface;

/**
 * Place the Magento order for a quote whose PayPossible approval the webhook didn't deliver (#11).
 *
 * The webhook places an order only if its order lookup succeeds, and PayPossible doesn't retry it. This asks
 * PayPossible directly instead: a lead's orders are reached through its loans (GET leads/:id/ → loans, then
 * GET loans/:id/ → orders). Each order found goes through CallbackProcessor::processOrder(), the webhook's own
 * checks, so nothing can be placed here that the webhook wouldn't place.
 */
class OrderRecovery
{
    /**
     * @var Client
     */
    private $client;

    /**
     * @var CallbackProcessor
     */
    private $processor;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param Client $client
     * @param CallbackProcessor $processor
     * @param LoggerInterface $logger
     */
    public function __construct(Client $client, CallbackProcessor $processor, LoggerInterface $logger)
    {
        $this->client = $client;
        $this->processor = $processor;
        $this->logger = $logger;
    }

    /**
     * Look for the quote's PayPossible orders and place the approved one.
     *
     * API failures and unusable ids are logged and skipped, so this only throws for unexpected errors.
     *
     * @param Quote $quote A quote GetCart bound to a lead
     * @return string|null The last CallbackProcessor::RESULT_* constant, or null when there was no order to try
     */
    public function recover(Quote $quote): ?string
    {
        $leadId = (string) $quote->getData('paypossible_lead_id');
        if ($leadId === '') {
            return null;
        }
        // The lead was created in the quote's store, with that website's merchant token.
        $storeId = (int) $quote->getStoreId();

        try {
            $lead = $this->client->getLead($leadId, $storeId);
        } catch (\InvalidArgumentException | ApiException $e) {
            $this->logFailure($quote, sprintf('lead %s lookup failed: %s', $leadId, $e->getMessage()));
            return null;
        }

        $result = null;
        foreach ($this->getIds($lead['loans'] ?? null) as $loanId) {
            try {
                $loan = $this->client->getLoan($loanId, $storeId);
            } catch (\InvalidArgumentException | ApiException $e) {
                $this->logFailure($quote, sprintf('loan %s lookup failed: %s', $loanId, $e->getMessage()));
                continue;
            }

            foreach ($this->getIds($loan['orders'] ?? null) as $orderId) {
                try {
                    $result = $this->processor->processOrder($orderId, $storeId);
                } catch (\Exception $e) {
                    // A verified order that couldn't be placed, e.g. an item went out of stock: needs a person.
                    $this->logger->error(sprintf(
                        'PayPossible recovery for quote %s: placing order %s failed: %s',
                        $quote->getId(),
                        $orderId,
                        $e->getMessage()
                    ));
                    return CallbackProcessor::RESULT_REJECTED;
                }
                if (in_array($result, [CallbackProcessor::RESULT_PLACED, CallbackProcessor::RESULT_DUPLICATE], true)) {
                    return $result;
                }
            }
        }
        return $result;
    }

    /**
     * The ids in a list of references: nested objects with an id, or URLs ending in the id.
     *
     * @param mixed $references
     * @return string[]
     */
    private function getIds($references): array
    {
        if (!is_array($references)) {
            return [];
        }
        $ids = [];
        foreach ($references as $reference) {
            if (is_array($reference) && is_scalar($reference['id'] ?? null)) {
                $ids[] = (string) $reference['id'];
            } elseif (is_string($reference)) {
                // The last path segment: "loan-1" for ".../loans/loan-1/?x=1", and for a bare "loan-1".
                $segments = explode('/', trim((string) preg_replace('/[?#].*$/', '', $reference), '/'));
                $ids[] = (string) end($segments);
            }
        }
        return array_values(array_filter($ids, static fn (string $id) => $id !== ''));
    }

    /**
     * Log a lookup that failed; recovery will try again on the next run.
     *
     * @param Quote $quote
     * @param string $message
     * @return void
     */
    private function logFailure(Quote $quote, string $message): void
    {
        $this->logger->warning(sprintf('PayPossible recovery for quote %s: %s', $quote->getId(), $message));
    }
}
