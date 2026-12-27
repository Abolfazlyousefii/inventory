<?php

namespace App\Services;

use Brick\Math\BigInteger;
use DomainException;
use Illuminate\Support\Collection;

/** Display prices only. No accounting lines, stock quantities or base prices are changed. */
final class SalesPrintFeeAllocator
{
    /**
     * Shares follow merchandise value before the order discount, excluding freight.
     * Keep all row metadata so manager previews and customer copies use identical prices.
     *
     * @param Collection<array-key, array{quantity:int,unitPrice:int,lineTotal:int}> $items
     */
    public static function allocate(Collection $items, int $fee): Collection
    {
        if ($fee === 0) {
            return $items;
        }

        $subtotal = $items->sum('lineTotal');
        if (! is_int($subtotal) || $subtotal <= 0 || $fee < -$subtotal || $fee > PHP_INT_MAX - $subtotal) {
            throw new DomainException('جمع کالاها برای سرشکن کردن کارمزد معتبر نیست.');
        }

        // Even a 15-digit quotation can overflow native integers during multiplication.
        $amount = BigInteger::of(abs($fee));
        $shares = $remainders = [];
        foreach ($items as $index => $item) {
            if ($item['quantity'] < 1 || $item['unitPrice'] < 0
                || $item['quantity'] * $item['unitPrice'] !== $item['lineTotal']) {
                throw new DomainException('مبلغ ردیف با تعداد و قیمت واحد مطابقت ندارد.');
            }
            [$share, $remainder] = $amount->multipliedBy($item['lineTotal'])->quotientAndRemainder($subtotal);
            $shares[$index] = $share->toInt();
            $remainders[$index] = $remainder->toInt();
        }

        // Largest remainder, preserving print order for ties. Never lose a rial.
        arsort($remainders);
        $unallocated = abs($fee) - array_sum($shares);
        foreach (array_slice(array_keys($remainders), 0, $unallocated) as $index) {
            ++$shares[$index];
        }

        $rows = [];
        foreach ($items as $index => $item) {
            $total = $item['lineTotal'] + ($fee < 0 ? -$shares[$index] : $shares[$index]);
            $unit = intdiv($total, $item['quantity']);
            $extra = $total % $item['quantity'];
            // A non-divisible share needs two adjacent prices, exactly one rial apart.
            foreach ([$item['quantity'] - $extra, $extra] as $increment => $quantity) {
                if ($quantity === 0) {
                    continue;
                }
                $row = $item;
                $row['sourceLine'] = $index;
                $row['baseUnitPrice'] = $item['unitPrice'];
                $row['quantity'] = $quantity;
                $row['unitPrice'] = $unit + $increment;
                $row['lineTotal'] = $quantity * $row['unitPrice'];
                if (array_key_exists('netUnitPrice', $row)) {
                    $row['netUnitPrice'] = $row['unitPrice'];
                }
                $rows[] = $row;
            }
        }

        return collect($rows);
    }
}
