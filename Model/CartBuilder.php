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

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;

/**
 * Builds the PayPossible cart payload for a quote.
 *
 * PayPossible computes total = sum(price x quantity) + tax + shipping - discount. The payload is built in
 * base currency so that total equals the quote's base grand total to the cent; the success callback relies
 * on that to check the financed amount.
 */
class CartBuilder
{
    /**
     * Build the cart payload.
     *
     * @param Quote $quote
     * @return array<string,mixed>
     * @throws LocalizedException When the quote can't be represented exactly as a PayPossible cart
     */
    public function build(Quote $quote): array
    {
        $items = [];
        $subtotalCents = 0;
        foreach ($quote->getAllVisibleItems() as $item) {
            // Visible items are top-level rows; their row totals already include configurable and bundle children.
            $rowCents = $this->toCents($item->getBaseRowTotal());
            if ($rowCents <= 0) {
                continue;
            }
            $items[] = $this->buildLine($item, $rowCents);
            $subtotalCents += $rowCents;
        }
        if (!$items) {
            throw new LocalizedException(__('The cart has no items that can be financed.'));
        }

        // Address-level totals include shipping tax and shipping discounts. Virtual quotes have no shipping address.
        $address = $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();
        $taxCents = $this->toCents($address->getBaseTaxAmount());
        $shippingCents = $this->toCents($address->getBaseShippingAmount());
        $discountCents = abs($this->toCents($address->getBaseDiscountAmount()));

        $cartTotalCents = $subtotalCents + $taxCents + $shippingCents - $discountCents;
        $grandTotalCents = $this->toCents($quote->getBaseGrandTotal());
        if ($cartTotalCents !== $grandTotalCents) {
            // Other totals (store credit, gift cards, fixed product tax, ...) have no PayPossible equivalent.
            throw new LocalizedException(__(
                'PayPossible cart total %1 does not match quote %2 grand total %3.',
                $this->format($cartTotalCents),
                $quote->getId(),
                $this->format($grandTotalCents)
            ));
        }

        return [
            'items' => $items,
            'shipping' => $this->format($shippingCents),
            'discount' => $this->format($discountCents),
            'tax' => $this->format($taxCents),
            'reference_id' => (string) $quote->getId(),
        ];
    }

    /**
     * Build one cart line, using a unit price when the row splits into whole cents and one line otherwise.
     *
     * @param Item $item
     * @param int $rowCents
     * @return array<string,mixed>
     */
    private function buildLine(Item $item, int $rowCents): array
    {
        $qty = (float) $item->getQty();
        $wholeQty = (int) $qty;
        $isWholeQty = $wholeQty >= 1 && (float) $wholeQty === $qty;

        if ($isWholeQty && $rowCents % $wholeQty === 0) {
            $description = $item->getName();
            $priceCents = intdiv($rowCents, $wholeQty);
            $quantity = $wholeQty;
        } else {
            // E.g. tax-inclusive prices whose excl-tax row total isn't qty x a whole-cent unit price.
            $description = sprintf('%s (x%s)', $item->getName(), $isWholeQty ? $wholeQty : $qty);
            $priceCents = $rowCents;
            $quantity = 1;
        }

        return [
            'reference_id' => (string) $item->getItemId(),
            'description' => $description,
            'sku' => $item->getSku(),
            'price' => $this->format($priceCents),
            'quantity' => $quantity,
        ];
    }

    /**
     * Convert a decimal amount to integer cents.
     *
     * @param mixed $amount
     * @return int
     */
    private function toCents($amount): int
    {
        return (int) round((float) $amount * 100);
    }

    /**
     * Format integer cents as a 2-place decimal string.
     *
     * @param int $cents
     * @return string
     */
    private function format(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
