<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use PayPossible\PaymentGateway\Model\CartBuilder;
use PHPUnit\Framework\TestCase;

class CartBuilderTest extends TestCase
{
    /**
     * @var CartBuilder
     */
    private $cartBuilder;

    protected function setUp(): void
    {
        $this->cartBuilder = new CartBuilder();
    }

    public function testCartTotalMatchesQuoteGrandTotalWithQuantityTaxShippingAndDiscount(): void
    {
        // PayPossible total = subtotal + tax + shipping - discount = 85.00 + 6.80 + 12.49 - 8.50.
        $quote = $this->createQuote(
            [$this->createItem(11, 'Chair', 'CH-1', 3, '75.00'), $this->createItem(12, 'Lamp', 'LA-1', 1, '10.00')],
            ['base_tax_amount' => '6.80', 'base_shipping_amount' => '12.49', 'base_discount_amount' => '-8.50'],
            '95.79'
        );

        $this->assertSame(
            [
                'items' => [
                    $this->line('11', 'Chair', 'CH-1', '25.00', 3),
                    $this->line('12', 'Lamp', 'LA-1', '10.00', 1),
                ],
                'shipping' => '12.49',
                'discount' => '8.50',
                'tax' => '6.80',
                'reference_id' => '42',
            ],
            $this->cartBuilder->build($quote)
        );
    }

    public function testRowThatDoesNotSplitIntoWholeCentUnitPriceIsSentAsOneLine(): void
    {
        $quote = $this->createQuote([$this->createItem(11, 'Chair', 'CH-1', 3, '10.00')], [], '10.00');

        $this->assertSame(
            [$this->line('11', 'Chair (x3)', 'CH-1', '10.00', 1)],
            $this->cartBuilder->build($quote)['items']
        );
    }

    public function testFractionalQuantityIsSentAsOneLine(): void
    {
        $quote = $this->createQuote([$this->createItem(11, 'Fabric', 'FA-1', 1.5, '15.00')], [], '15.00');

        $this->assertSame(
            [$this->line('11', 'Fabric (x1.5)', 'FA-1', '15.00', 1)],
            $this->cartBuilder->build($quote)['items']
        );
    }

    public function testFreeItemsAreLeftOut(): void
    {
        $quote = $this->createQuote(
            [$this->createItem(11, 'Chair', 'CH-1', 1, '20.00'), $this->createItem(12, 'Gift', 'GI-1', 1, '0.00')],
            [],
            '20.00'
        );

        $this->assertCount(1, $this->cartBuilder->build($quote)['items']);
    }

    public function testVirtualQuoteTakesTotalsFromBillingAddress(): void
    {
        $quote = $this->createQuote(
            [$this->createItem(11, 'Warranty', 'WA-1', 1, '50.00')],
            ['base_tax_amount' => '4.00'],
            '54.00',
            true
        );

        $this->assertSame('4.00', $this->cartBuilder->build($quote)['tax']);
    }

    public function testQuoteWithTotalsPayPossibleCannotRepresentIsRejected(): void
    {
        // E.g. store credit or a gift card lowered the grand total below subtotal + tax + shipping - discount.
        $quote = $this->createQuote([$this->createItem(11, 'Chair', 'CH-1', 1, '100.00')], [], '80.00');
        $this->expectException(LocalizedException::class);

        $this->cartBuilder->build($quote);
    }

    public function testQuoteWithoutPricedItemsIsRejected(): void
    {
        $quote = $this->createQuote([$this->createItem(11, 'Gift', 'GI-1', 1, '0.00')], [], '0.00');
        $this->expectException(LocalizedException::class);

        $this->cartBuilder->build($quote);
    }

    /**
     * Expected cart line.
     *
     * @param string $referenceId
     * @param string $description
     * @param string $sku
     * @param string $price
     * @param int $quantity
     * @return array
     */
    private function line(string $referenceId, string $description, string $sku, string $price, int $quantity): array
    {
        return [
            'reference_id' => $referenceId,
            'description' => $description,
            'sku' => $sku,
            'price' => $price,
            'quantity' => $quantity,
        ];
    }

    /**
     * @param int $id
     * @param string $name
     * @param string $sku
     * @param int|float $qty
     * @param string $baseRowTotal
     * @return Item
     */
    private function createItem(int $id, string $name, string $sku, $qty, string $baseRowTotal): Item
    {
        $item = $this->getMockBuilder(Item::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $item->setData(
            ['item_id' => $id, 'name' => $name, 'sku' => $sku, 'qty' => $qty, 'base_row_total' => $baseRowTotal]
        );

        return $item;
    }

    /**
     * @param array $totals
     * @return Address
     */
    private function createAddress(array $totals): Address
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $address->setData($totals);

        return $address;
    }

    /**
     * @param Item[] $items
     * @param array $addressTotals
     * @param string $baseGrandTotal
     * @param bool $isVirtual
     * @return Quote
     */
    private function createQuote(
        array $items,
        array $addressTotals,
        string $baseGrandTotal,
        bool $isVirtual = false
    ): Quote {
        $totalsAddress = $this->createAddress($addressTotals);
        $emptyAddress = $this->createAddress([]);

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getAllVisibleItems', 'isVirtual', 'getShippingAddress', 'getBillingAddress'])
            ->getMock();
        $quote->method('getId')->willReturn(42);
        $quote->method('getAllVisibleItems')->willReturn($items);
        $quote->method('isVirtual')->willReturn($isVirtual);
        $quote->method('getShippingAddress')->willReturn($isVirtual ? $emptyAddress : $totalsAddress);
        $quote->method('getBillingAddress')->willReturn($isVirtual ? $totalsAddress : $emptyAddress);
        $quote->setData('base_grand_total', $baseGrandTotal);

        return $quote;
    }
}
