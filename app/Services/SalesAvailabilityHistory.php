<?php

namespace App\Services;

use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Positive stock at any sample makes the SKU available on that day. A warehouse
 * with no available SKUs still needs a heartbeat, unlike a missed observation.
 */
final class SalesAvailabilityHistory
{
    private const TABLE = 'sales_availability_days';

    public function capture(): int
    {
        if (! Schema::hasTable(self::TABLE)) {
            return 0;
        }

        $now = now('Asia/Tehran');
        $slot = $now->hour * 4 + intdiv($now->minute, 15);
        $day = $now->toDateString();

        return DB::transaction(function () use ($day, $slot) {
            $warehouses = DB::table('warehouses')->whereIn('type', ['central', 'showroom'])
                ->where('is_active', true)->whereNull('parent_id')->orderBy('id')->get(['id', 'type']);
            $saved = 0;
            foreach ($warehouses as $warehouse) {
                $key = ['warehouse_id' => $warehouse->id, 'day' => $day];
                // A manual run and the scheduler may start in the same quarter hour.
                DB::table(self::TABLE)->upsert(
                    [$key + ['samples' => str_repeat('0', 96), 'skus' => '{}']],
                    ['warehouse_id', 'day'], ['warehouse_id']
                );
                $query = DB::table(self::TABLE)->where($key);
                $row = $query->lockForUpdate()->first();
                if ($row->samples[$slot] === '1') {
                    continue;
                }

                $skus = json_decode($row->skus, true, flags: JSON_THROW_ON_ERROR);
                foreach ($this->available((int) $warehouse->id, $warehouse->type === 'central') as $id => $variants) {
                    $skus[$id] = array_values(array_unique(array_merge($skus[$id] ?? [], $variants)));
                }
                $row->samples[$slot] = '1';
                $query->update(['samples' => $row->samples, 'skus' => json_encode($skus, JSON_THROW_ON_ERROR)]);
                $saved++;
            }

            return $saved;
        }, 3);
    }

    private function available(int $warehouseId, bool $central): array
    {
        $products = Product::query()->select('products.id')->where('products.is_sellable', true);
        if ($central) {
            app(InventoryCountFreezeService::class)->excludeBlockedProducts($products);
        }
        // Reservations have already reduced warehouse_stocks.quantity. Parent
        // rows for products with variants are aggregates, never separate SKUs.
        $physical = DB::table('warehouse_stocks as w')
            ->leftJoin('product_variants as v', fn ($join) => $join
                ->on('v.id', 'w.product_variant_id')->on('v.product_id', 'w.product_id'))
            ->where('w.warehouse_id', $warehouseId)->where('w.quantity', '>', 0)
            ->whereIn('w.product_id', $products)
            ->where(function ($q) {
                $q->where(fn ($v) => $v->where('v.is_active', true)->where('v.sales_enabled', true))
                    ->orWhere(fn ($p) => $p->whereNull('w.product_variant_id')
                        ->whereNotExists(fn ($v) => $v->selectRaw('1')->from('product_variants as child')
                            ->whereColumn('child.product_id', 'w.product_id')));
            })
            ->select('w.product_id', 'w.product_variant_id as variant_id');

        if ($central) {
            $physical->whereNotIn('w.product_id', Product::query()->select('id')
                ->where('is_bundle', true)->where('bundle_stock_mode', 'automatic'));
            $physical->unionAll($this->availableAutomaticBundles($products));
        }

        $result = [];
        foreach ($physical->cursor() as $row) {
            $result[$row->product_id][] = (int) $row->variant_id;
        }

        return $result;
    }

    /** A complete recipe must be covered by protected allocations, not by component free stock. */
    private function availableAutomaticBundles(Builder $products): \Illuminate\Database\Query\Builder
    {
        return DB::table('product_bundle_components as r')
            ->join('product_variants as b', 'b.id', 'r.bundle_variant_id')
            ->leftJoin('product_variants as v', 'v.id', 'r.component_variant_id')
            ->leftJoin('products as p', 'p.id', 'v.product_id')
            ->leftJoin('bundle_component_allocations as a', fn ($j) => $j
                ->on('a.bundle_variant_id', 'b.id')->on('a.component_variant_id', 'r.component_variant_id'))
            ->whereIn('b.product_id', (clone $products)->where('is_bundle', true)->where('bundle_stock_mode', 'automatic'))
            ->where('b.is_active', true)->where('b.sales_enabled', true)
            ->groupBy('b.product_id', 'b.id')->select('b.product_id', 'b.id as variant_id')
            ->havingRaw('MIN(CASE WHEN r.quantity > 0 AND a.remaining >= r.quantity
                AND v.is_active = 1 AND v.sales_enabled = 1 AND p.is_sellable = 1
                AND p.is_bundle = 0 THEN 1 ELSE 0 END) = 1');
    }

    /** @param array<string,bool>|null $eligibleSkus Optional catalogue filter, applied before grouping. */
    public function days(string $from, string $to, array $warehouseIds, string $group, ?array $eligibleSkus = null): array
    {
        $to = min($to, CarbonImmutable::yesterday('Asia/Tehran')->toDateString());
        $warehouseIds = array_unique(array_filter(array_map('intval', $warehouseIds)));
        $report = ['covered' => false, 'start' => null, 'through' => $to >= $from ? $to : null,
            'counts' => [], 'dates' => [], 'observed' => []];
        if (! $warehouseIds || ! Schema::hasTable(self::TABLE)) {
            return $report;
        }

        $query = DB::table(self::TABLE)->whereIn('warehouse_id', $warehouseIds);
        $report['start'] = (clone $query)->min('day');
        if ($to < $from || ! $report['start'] || $report['start'] > $to) {
            return $report;
        }

        $sets = [];
        foreach ($query->whereBetween('day', [$from, $to])->orderBy('day')->cursor() as $row) {
            if (! $this->sufficientSamples($row->samples)) {
                continue;
            }
            if ($row->day !== ($currentDay ?? null)) {
                $currentDay = $row->day;
                $sets = [];
            }
            $sets[] = $row->skus;
            // A combined report is only known where every requested source was observed.
            if (count($sets) !== count($warehouseIds)) {
                continue;
            }
            $report['observed'][$currentDay] = true;
            foreach ($sets as $set) {
                foreach (json_decode($set, true, flags: JSON_THROW_ON_ERROR) as $product => $variants) {
                    foreach ($variants as $variant) {
                        $sku = $product.':'.$variant;
                        if ($eligibleSkus !== null && ! isset($eligibleSkus[$sku])) {
                            continue;
                        }
                        $key = $group === 'product' ? $product.':0' : $sku;
                        $report['dates'][$key][$currentDay] = true;
                        if ($group === 'product') {
                            break;
                        }
                    }
                }
            }
        }
        $report['counts'] = array_map('count', $report['dates']);
        $expected = CarbonImmutable::parse($from, 'Asia/Tehran')->diff(CarbonImmutable::parse($to, 'Asia/Tehran'))->days + 1;
        $report['covered'] = count($report['observed']) === $expected;

        return $report;
    }

    private function sufficientSamples(string $samples): bool
    {
        // Allow isolated scheduler delays. Never accept a gap longer than an
        // hour, including across midnight, or an incompletely monitored day.
        return strlen($samples) === 96 && substr_count($samples, '1') >= 92
            && ! str_contains($samples, '0000')
            && ! str_starts_with($samples, '00') && ! str_ends_with($samples, '00');
    }
}
