<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Model\Points;
use MageOS\Loyalty\Model\Total\Quote as QuoteTotal;
use Magento\Framework\DataObject;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the loyalty points quote total collector.
 */
class QuoteTotalTest extends TestCase
{
    /**
     * Requested points, balance, rate, grand total => grand total left, amount, points spent; then multi-address
     * checkout, maximum points per order and maximum share of the subtotal (80.00 in every case).
     *
     * @return array<string, array{0: int, 1: int, 2: float, 3: float, 4: float, 5: float, 6: ?int, 7?: bool,
     *     8?: int, 9?: float}>
     */
    public static function cases(): array
    {
        return [
            'all requested points' => [500, 1000, 0.01, 100.0, 95.0, 5.0, 500],
            'capped by balance' => [5000, 300, 0.01, 100.0, 97.0, 3.0, 300],
            'capped by grand total' => [900, 900, 0.5, 100.0, 0.0, 100.0, 200],
            'rate of zero' => [500, 1000, 0.0, 100.0, 100.0, 0.0, null],
            'nothing requested' => [0, 1000, 0.01, 100.0, 100.0, 0.0, null],
            'points worth less than a cent pay nothing' => [5, 5, 0.001, 100.0, 100.0, 0.0, null],
            'amount rounded down, never more points than asked' => [15, 15, 0.001, 100.0, 99.99, 0.01, 10],
            'negative balance (refund of spent points) adds nothing' => [500, -40, 0.01, 100.0, 100.0, 0.0, null],
            'multi-address checkout deducts nothing' => [500, 1000, 0.01, 100.0, 100.0, 0.0, 500, true],
            'capped by the maximum points per order' => [500, 1000, 0.01, 100.0, 97.0, 3.0, 300, false, 300],
            'under the maximum points per order' => [200, 1000, 0.01, 100.0, 98.0, 2.0, 200, false, 300],
            'capped by the share of the subtotal' => [5000, 5000, 0.01, 100.0, 80.0, 20.0, 2000, false, 0, 25.0],
            'share of the subtotal rounded down to cents' => [5000, 5000, 0.01, 100.0, 88.01, 11.99, 1199, false, 0,
                14.99],
            'both caps: the lower one wins' => [5000, 5000, 0.01, 100.0, 90.0, 10.0, 1000, false, 1000, 50.0],
            'a share of 100% leaves the grand total as the cap' => [9000, 9000, 0.01, 100.0, 20.0, 80.0, 8000, false,
                0, 100.0],
            'caps never raise the points of a negative balance' => [500, -40, 0.01, 100.0, 100.0, 0.0, null, false,
                300, 50.0],
        ];
    }

    /**
     * Points are capped by the balance, the grand total and the spending caps of the order, and only the points
     * actually used are kept; the multi-address checkout uses none.
     */
    #[DataProvider('cases')]
    public function testCollect(
        int $requested,
        int $balance,
        float $rate,
        float $grandTotal,
        float $expectedTotal,
        float $expectedAmount,
        ?int $expectedPoints,
        bool $multiShipping = false,
        int $maxPoints = 0,
        float $maxShare = 0.0
    ): void {
        $points = $this->createStub(Points::class);
        $points->method('getBalance')->willReturn($balance);
        $points->method('getPointValue')->willReturn($rate);
        $points->method('getMaxPointsPerOrder')->willReturn($maxPoints);
        $points->method('getMaxShareOfSubtotal')->willReturn($maxShare);
        $points->method('canPayGiftCards')->willReturn(true);
        $priceCurrency = $this->createStub(PriceCurrencyInterface::class);
        $priceCurrency->method('convertAndRound')->willReturnArgument(0);
        $assignment = $this->createStub(ShippingAssignmentInterface::class);
        $assignment->method('getItems')->willReturn(['item']);

        $data = ['loyalty_points' => $requested, 'customer_id' => 1, 'is_multi_shipping' => $multiShipping];
        $quote = $this->createStub(Quote::class);
        $quote->method('getData')->willReturnCallback(fn ($key) => $data[$key] ?? null);
        $quote->method('setData')->willReturnCallback(function ($key, $value) use (&$data, $quote) {
            $data[$key] = $value;
            return $quote;
        });
        $total = new Total([], new Json());
        $total->setBaseGrandTotal($grandTotal)->setGrandTotal($grandTotal)->setBaseSubtotal(80.0);

        (new QuoteTotal($points, $priceCurrency))->collect($quote, $assignment, $total);

        $this->assertSame($expectedTotal, (float) $total->getBaseGrandTotal());
        $this->assertSame($expectedAmount, $data['base_loyalty_amount']);
        $this->assertSame($expectedAmount, $data['loyalty_amount']);
        $this->assertSame($expectedPoints, $data['loyalty_points']);
    }

    /**
     * Pay for gift cards, maximum share of the subtotal => amount paid with points.
     *
     * @return array<string, array{0: bool, 1: float, 2: float}>
     */
    public static function giftCardCases(): array
    {
        return [
            'gift cards paid with points' => [true, 0.0, 100.0],
            'gift cards left out of the grand total' => [false, 0.0, 70.0],
            'gift cards paid, share of the whole subtotal' => [true, 50.0, 40.0],
            'gift cards left out of the subtotal the share applies to' => [false, 50.0, 27.5],
        ];
    }

    /**
     * With "Pay for Gift Cards with Points" off, gift card lines (30.00 with tax, 25.00 without) are not payable.
     */
    #[DataProvider('giftCardCases')]
    public function testGiftCardLines(bool $payGiftCards, float $maxShare, float $expectedAmount): void
    {
        $data = $this->collectGiftCardQuote($payGiftCards, $maxShare, 100.0, 80.0, [
            new DataObject([
                'product' => new DataObject(['is_giftcard' => 1]),
                'base_row_total' => 25.0,
                'base_tax_amount' => 5.0,
            ]),
            new DataObject([
                'product' => new DataObject(),
                'base_row_total' => 55.0,
                'base_tax_amount' => 15.0,
            ]),
        ]);

        $this->assertSame($expectedAmount, $data['base_loyalty_amount']);
        $this->assertSame((int) round($expectedAmount * 100), $data['loyalty_points']);
    }

    /**
     * A discounted gift card line weighs its row total, plus the tax on the discounted price, minus the discount.
     *
     * The gift card (100.00, tax 10% charged on 80.00 after a 20.00 discount) weighs 88.00 in the grand total,
     * not 90.00 as its row total with the tax before the discount, minus the discount, would say.
     */
    public function testDiscountedTaxedGiftCardLine(): void
    {
        $data = $this->collectGiftCardQuote(false, 0.0, 143.0, 150.0, [
            new DataObject([
                'product' => new DataObject(['is_giftcard' => 1]),
                'base_row_total' => 100.0,
                'base_row_total_incl_tax' => 110.0,
                'base_tax_amount' => 8.0,
                'base_discount_amount' => 20.0,
            ]),
            new DataObject([
                'product' => new DataObject(),
                'base_row_total' => 50.0,
                'base_row_total_incl_tax' => 55.0,
                'base_tax_amount' => 5.0,
            ]),
        ]);

        $this->assertSame(55.0, $data['base_loyalty_amount']);
    }

    /**
     * Collect a quote with 200.00 worth of points on the given lines and return the quote data.
     *
     * @param bool $payGiftCards
     * @param float $maxShare
     * @param float $grandTotal
     * @param float $subtotal
     * @param DataObject[] $items
     * @return array<string, mixed>
     */
    private function collectGiftCardQuote(
        bool $payGiftCards,
        float $maxShare,
        float $grandTotal,
        float $subtotal,
        array $items
    ): array {
        $points = $this->createStub(Points::class);
        $points->method('getBalance')->willReturn(20000);
        $points->method('getPointValue')->willReturn(0.01);
        $points->method('getMaxShareOfSubtotal')->willReturn($maxShare);
        $points->method('canPayGiftCards')->willReturn($payGiftCards);
        $priceCurrency = $this->createStub(PriceCurrencyInterface::class);
        $priceCurrency->method('convertAndRound')->willReturnArgument(0);
        $assignment = $this->createStub(ShippingAssignmentInterface::class);
        $assignment->method('getItems')->willReturn(['item']);

        $data = ['loyalty_points' => 20000, 'customer_id' => 1];
        $quote = $this->createStub(Quote::class);
        $quote->method('getData')->willReturnCallback(fn ($key) => $data[$key] ?? null);
        $quote->method('setData')->willReturnCallback(function ($key, $value) use (&$data, $quote) {
            $data[$key] = $value;
            return $quote;
        });
        $quote->method('getAllVisibleItems')->willReturn($items);
        $total = new Total([], new Json());
        $total->setBaseGrandTotal($grandTotal)->setGrandTotal($grandTotal)->setBaseSubtotal($subtotal);

        (new QuoteTotal($points, $priceCurrency))->collect($quote, $assignment, $total);

        return $data;
    }
}
