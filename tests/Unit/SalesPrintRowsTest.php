<?php

namespace Tests\Unit;

use App\Services\SalesPrintFeeAllocator;
use App\Services\SalesPrintRows;
use PHPUnit\Framework\TestCase;

final class SalesPrintRowsTest extends TestCase
{
    public function test_same_product_and_price_combine_in_first_seen_order_before_discounts(): void
    {
        $items = collect([
            7 => ['lineDiscount' => 9, 'lineTotal' => 191] + $this->item('گارد | A15', 2),
            2 => ['productId' => 2] + $this->item('A15', 4),
            9 => $this->item('A25', 3),
            5 => $this->item('A15', 1),
            8 => $this->item('A15', 2, 101),
        ]);
        $rows = SalesPrintRows::group($items);

        $this->assertSame([0, 1, 2], $rows->keys()->all());
        $this->assertSame([
            'productName' => 'گارد', 'quantity' => 6, 'unitPrice' => 100, 'lineTotal' => 600,
            'variants' => [['label' => 'A15', 'quantity' => 3], ['label' => 'A25', 'quantity' => 3]],
            'bundle_contents' => [],
        ], $rows[0]);
        $this->assertSame([600, 400, 202], $rows->pluck('lineTotal')->all());
        $this->assertSame(191, $items[7]['lineTotal']);
    }

    public function test_only_mixed_variants_show_the_quantity_without_a_variant(): void
    {
        $items = collect([$this->item('بدون تنوع', 1), $this->item('', 2), $this->item('گارد', 3)]);
        $this->assertSame([], SalesPrintRows::group($items)->first()['variants']);
        $items->push($this->item('مشکی', 4));
        $this->assertSame([
            ['label' => 'بدون تنوع', 'quantity' => 6],
            ['label' => 'مشکی', 'quantity' => 4],
        ], SalesPrintRows::group($items)->first()['variants']);
        $this->assertSame([], SalesPrintRows::group(collect())->all());
    }

    public function test_fee_split_keeps_the_one_rial_difference_and_exact_totals(): void
    {
        $items = collect([$this->item('سفید', 3), $this->item('مشکی', 2)]);
        $rows = SalesPrintRows::group(SalesPrintFeeAllocator::allocate($items, 2));
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['unitPrice']);
        $this->assertSame([100 => 3, 101 => 2], $rows[0]['priceParts']);
        $this->assertSame(5, $rows[0]['quantity']);
        $this->assertSame(502, $rows[0]['lineTotal']);
        $this->assertSame([
            ['label' => 'سفید', 'quantity' => 3],
            ['label' => 'مشکی', 'quantity' => 2],
        ], $rows[0]['variants']);
    }

    public function test_bundle_contents_are_per_pack_and_distinct_recipes_stay_separate(): void
    {
        $pack = [['name' => 'کابل', 'variant' => 'سفید', 'quantity' => 2]];
        $other = [['name' => 'کابل', 'variant' => 'سفید', 'quantity' => 3]];
        $rows = SalesPrintRows::group(collect([
            ['bundle_contents' => $pack] + $this->item('آبی', 1),
            ['bundle_contents' => $other] + $this->item('آبی', 2),
            ['bundle_contents' => $pack] + $this->item('مشکی', 3),
            $this->item('آبی', 1),
        ]));
        $this->assertSame([$pack, $other, []], $rows->pluck('bundle_contents')->all());
        $this->assertSame([4, 2, 1], $rows->pluck('quantity')->all());
    }

    private function item(string $variant, int $quantity, int $price = 100): array
    {
        return [
            'productId' => 1, 'productName' => 'گارد', 'variantDescription' => $variant,
            'quantity' => $quantity, 'unitPrice' => $price, 'lineTotal' => $quantity * $price,
            'lineDiscount' => 0, 'bundle_contents' => [],
        ];
    }
}
