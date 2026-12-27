<?php

namespace App\Services;

use Illuminate\Support\Collection;

/** Customer copy only. Group the final printed prices after any fee allocation. */
final class SalesPrintRows
{
    private const NO_VARIANT = 'بدون تنوع';

    /**
     * @return Collection<int, array{productName:string,quantity:int,unitPrice:?int,priceParts?:array<int,int>,lineTotal:int,variants:list<array{label:string,quantity:int}>,bundle_contents:array}>
     */
    public static function group(Collection $items): Collection
    {
        // A bundle's per-unit recipe belongs to its row, even on historical invoices.
        return $items->groupBy(static fn (array $item) => serialize([
            (string) ($item['productId'] ?? 'name:'.$item['productName']),
            // A one-rial rounding split is still one product at one original price.
            $item['baseUnitPrice'] ?? $item['unitPrice'],
            $item['bundle_contents'] ?? [],
        ]))->map(static function (Collection $parts): array {
            $first = $parts->first();
            $quantity = 0;
            $total = 0;
            $prices = [];
            $variants = [];
            foreach ($parts as $part) {
                $quantity += $part['quantity'];
                $total += $part['quantity'] * $part['unitPrice'];
                $prices[$part['unitPrice']] = ($prices[$part['unitPrice']] ?? 0) + $part['quantity'];
                $label = self::variantLabel($part);
                $variants[$label] ??= ['label' => $label, 'quantity' => 0];
                $variants[$label]['quantity'] += $part['quantity'];
            }

            return [
                'productName' => $first['productName'],
                'quantity' => $quantity,
                'unitPrice' => count($prices) === 1 ? $first['unitPrice'] : null,
                ...count($prices) > 1 ? ['priceParts' => $prices] : [],
                // Discounts are shown once in the document summary, never in the gross row.
                'lineTotal' => $total,
                'variants' => count($variants) === 1 && isset($variants[self::NO_VARIANT])
                    ? [] : array_values($variants),
                'bundle_contents' => $first['bundle_contents'] ?? [],
            ];
        })->values();
    }

    private static function variantLabel(array $item): string
    {
        $label = trim((string) ($item['variantDescription'] ?? ''));
        $name = preg_quote($item['productName'], '/');
        $label = preg_replace('/^'.$name.'(?:[\s|—–-]+|$)/u', '', $label);

        $label = $label === '' ? self::NO_VARIANT : $label;
        if (! empty($item['sourceWarehouseId'])) {
            return $label === self::NO_VARIANT ? 'شوروم' : $label.' · شوروم';
        }

        return $label;
    }
}
