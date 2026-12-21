<?php

namespace App\Services;

use App\Models\Invoice;
use App\Support\SalesDocumentTotals;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/** All monetary measures keep the invoice's original allocation, even for excluded lines. */
class TopProductsReportService
{
    public const MIN_DAYS = 7;

    public const COVER_DAYS = 7;

    public const STAGNANT_DAYS = 21;

    public function report(array $filters): array
    {
        $catalog = new ProductReportCatalog($filters);
        $metrics = app(ProductReportMetrics::class);
        $history = app(SalesAvailabilityHistory::class)->days(
            $filters['from'], $filters['to'], $catalog->warehouses, $filters['group'], $catalog->eligible
        );
        $base = DB::table('invoices as i')->leftJoin('preinvoice_orders as po', 'po.id', '=', 'i.preinvoice_order_id')
            ->where('i.status', Invoice::STATUS_SHIPPED)->whereNull('i.cancelled_at');
        if (! empty($filters['seller_id'])) {
            $base->whereRaw(Invoice::effectiveSellerSql('i', 'po').' = ?', [(int) $filters['seller_id']]);
        }
        $from = CarbonImmutable::parse($filters['from'])->startOfDay();
        $end = CarbonImmutable::parse($filters['to'])->startOfDay()->min(today())->addDay();
        $previous = [];
        if ($end->greaterThan($from)) {
            $prior = (clone $base)->where('i.shipped_at', '>=', $from->subDays((int) $from->diffInDays($end)))->where('i.shipped_at', '<', $from);
            foreach ($this->quantities($prior, $catalog) as $line) {
                if (! $catalog->accepts($line)) {
                    continue;
                }
                $key = $catalog->key((int) $line->product_id, (int) $line->variant_id);
                $previous[$key] = ($previous[$key] ?? 0) + (int) $line->quantity;
            }
        }
        $undated = [];
        foreach ($this->quantities((clone $base)->whereNull('i.shipped_at'), $catalog, true) as $line) {
            if ($catalog->accepts($line)) {
                $undated[$line->invoice_id] = true;
            }
        }

        $sales = [];
        $invoiceCount = 0;
        $invoices = $trend = $customers = [];
        $query = (clone $base)->where('i.shipped_at', '>=', $from)->where('i.shipped_at', '<', $end);
        $query->select('i.*')->chunkById(200, function ($batch) use (
            &$sales, &$invoiceCount, &$invoices, &$trend, &$customers, $filters, $catalog, $metrics
        ) {
            $items = DB::table('invoice_items as ii')->leftJoin('products as p', 'p.id', '=', 'ii.product_id')
                ->whereIn('ii.invoice_id', $batch->pluck('id'))->orderBy('ii.id')
                ->select('ii.*', 'p.name', 'p.category_id')->get();
            $returned = $metrics->linkedReturns($items->pluck('id')->all());
            $byInvoice = $items->groupBy('invoice_id');
            foreach ($batch as $invoice) {
                $invoice->items = $byInvoice->get($invoice->id, collect());
                $totals = SalesDocumentTotals::fromDocument($invoice);
                $subtotal = (int) $totals['subtotal_after_product_discount'];
                $extraDiscount = max($subtotal - (int) $totals['subtotal_after_discount'], 0);
                $cumulative = $allocated = $invoiceQuantity = $invoiceRevenue = 0;
                $baskets = [];
                $day = substr($invoice->shipped_at, 0, 10);
                foreach ($invoice->items as $item) {
                    $net = SalesDocumentTotals::lineTotal($item);
                    $cumulative += $net;
                    $next = $subtotal > 0 ? (int) round($extraDiscount * ($cumulative / $subtotal)) : 0;
                    $revenue = $net - ($next - $allocated);
                    $allocated = $next;
                    if (! $catalog->accepts($item)) {
                        continue;
                    }

                    $key = $catalog->key((int) $item->product_id, (int) $item->variant_id);
                    $sales[$key] ??= ['quantity' => 0, 'revenue' => 0, 'return_qty' => $returned === null ? null : 0,
                        'clients' => [], 'days' => [], 'invoice_count' => 0, 'largest' => 0];
                    $sales[$key]['quantity'] += (int) $item->quantity;
                    $sales[$key]['revenue'] += $revenue;
                    if ($returned !== null) {
                        $sales[$key]['return_qty'] += (int) ($returned[$item->id] ?? 0);
                    }
                    $baskets[$key] = ($baskets[$key] ?? 0) + (int) $item->quantity;
                    $invoiceQuantity += (int) $item->quantity;
                    $invoiceRevenue += $revenue;
                }
                if (! $baskets) {
                    continue;
                }
                foreach ($baskets as $key => $qty) {
                    $sales[$key]['days'][$day] = true;
                    if (! empty($invoice->customer_id)) {
                        $customers[$invoice->customer_id] = true;
                        $sales[$key]['clients'][$invoice->customer_id] = true;
                    }
                    $sales[$key]['invoice_count']++;
                    $sales[$key]['largest'] = max($sales[$key]['largest'], $qty);
                }
                $invoiceCount++;
                $trend[$day] ??= ['day' => $day, 'quantity' => 0, 'revenue' => 0];
                $trend[$day]['quantity'] += $invoiceQuantity;
                $trend[$day]['revenue'] += $invoiceRevenue;
                if (! empty($filters['product_id'])) {
                    $invoices[] = ['id' => $invoice->id, 'uuid' => $invoice->uuid ?? (string) $invoice->id,
                        'shipped_at' => $invoice->shipped_at, 'quantity' => $invoiceQuantity, 'revenue' => $invoiceRevenue];
                }
            }
        }, 'i.id', 'id');

        [$units, $unmatched] = $this->observedOrders($base, $catalog, $metrics, $history);
        $rows = $unsold = $stagnant = $insufficient = $supply = [];
        $observed = count($history['observed']);
        $allowStockViews = empty($filters['seller_id']) && $catalog->known;
        $keys = array_keys($sales);
        if ($allowStockViews) {
            foreach ($catalog->stock as $key => $stock) {
                if ($stock > 0 && ! isset($sales[$key])) {
                    $keys[] = $key;
                }
            }
        }
        foreach ($keys as $key) {
            $sold = $sales[$key] ?? null;
            $days = $observed ? ($history['counts'][$key] ?? 0) : null;
            $qty = (int) ($sold['quantity'] ?? 0);
            $stock = $catalog->known ? ($catalog->stock[$key] ?? 0) : null;
            $measured = $days >= self::MIN_DAYS && ! isset($unmatched[$key]) && $catalog->items[$key]['is_active'];
            $rate = $measured ? ($units[$key] ?? 0) / $days : null;
            $coverage = $allowStockViews && $rate > 0 ? $stock / $rate : null;
            $row = $catalog->items[$key] + [
                'quantity' => $qty, 'revenue' => $sold['revenue'] ?? 0, 'stock' => $stock, 'share' => null,
                'invoice_count' => $sold['invoice_count'] ?? 0, 'buyers' => count($sold['clients'] ?? []),
                'days_sold' => count($sold['days'] ?? []), 'return_qty' => $sold['return_qty'] ?? null,
                'largest_share' => $qty ? round(100 * $sold['largest'] / $qty, 2) : null,
                'previous_quantity' => $previous[$key] ?? 0, 'available_days' => $days,
                'observed_quantity' => $days !== null ? ($units[$key] ?? 0) : null,
                'velocity' => $rate, 'coverage' => $coverage,
            ];
            if ($sold) {
                $rows[] = $row;
            } else {
                $unsold[] = $row;
            }
            if ($rate === null && $row['is_active']) {
                $insufficient[] = $row;
            }
            if ($coverage !== null && $coverage <= self::COVER_DAYS) {
                $supply[] = $row;
            }
            if (! $sold && $rate !== null && $rate == 0 && $days >= self::STAGNANT_DAYS && $history['covered']) {
                $stagnant[] = $row;
            }
        }
        $summary = ['quantity' => (int) array_sum(array_column($rows, 'quantity')),
            'revenue' => (int) array_sum(array_column($rows, 'revenue')), 'invoices' => $invoiceCount,
            'items' => count($rows), 'buyers' => count($customers)];
        $metric = $filters['metric'];
        $this->sort($rows, $metric, ($filters['ranking'] ?? 'most') === 'least');
        $this->sort($unsold, 'stock', false);
        $this->sort($insufficient, 'stock', false);
        $this->sort($stagnant, 'stock', false);
        $this->sort($supply, 'coverage', true);
        if (isset($summary[$metric]) && in_array($metric, ['quantity', 'revenue'], true)) {
            foreach ($rows as &$row) {
                $row['share'] = $summary[$metric] > 0 ? round($row[$metric] / $summary[$metric] * 100, 2) : 0;
            }
            unset($row);
        }
        ksort($trend);

        return compact('rows', 'summary', 'invoices', 'unsold', 'supply', 'stagnant', 'insufficient') + [
            'trend' => array_values($trend), 'stock_available' => $catalog->known, 'undated_invoices' => count($undated),
            'observed_days' => $observed, 'history_start' => $history['start'], 'through' => $history['through'],
            'history_complete' => $history['covered'],
        ];
    }

    private function quantities(Builder $query, ProductReportCatalog $catalog, bool $byInvoice = false): LazyCollection
    {
        $cols = ['ii.product_id', 'ii.variant_id'];
        if ($byInvoice) {
            $cols[] = 'ii.invoice_id';
        }
        if ($catalog->hasSource) {
            $cols[] = 'ii.source_warehouse_id';
        }

        return $query->join('invoice_items as ii', 'ii.invoice_id', '=', 'i.id')
            ->where('ii.quantity', '>', 0)->select($cols)->selectRaw('SUM(ii.quantity) AS quantity')
            ->groupBy(...$cols)->cursor();
    }

    /** The denominator and numerator use exactly the same observed dates, independent of shipment lag. */
    private function observedOrders(Builder $base, ProductReportCatalog $catalog, ProductReportMetrics $metrics, array $history): array
    {
        $units = $unmatched = [];
        if (! $history['observed']) {
            return [[], []];
        }
        $query = (clone $base)->where('i.shipped_at', '>=', min(array_keys($history['observed'])))->select('i.id', 'i.shipped_at');
        $query->chunkById(200, function ($batch) use ($catalog, $history, $metrics, &$units, &$unmatched) {
            $dates = $metrics->orderDates($batch->pluck('id')->all());
            $ids = array_keys(array_filter($dates, fn ($date) => isset($history['observed'][$date])));
            foreach ($batch as $invoice) {
                if (! isset($dates[$invoice->id]) && substr($invoice->shipped_at, 0, 10) <= $history['through']) {
                    $ids[] = $invoice->id;
                }
            }
            if (! $ids) {
                return;
            }
            foreach (DB::table('invoice_items')->whereIn('invoice_id', $ids)->get() as $item) {
                if (! $catalog->accepts($item)) {
                    continue;
                }
                $key = $catalog->key((int) $item->product_id, (int) $item->variant_id);
                if (! isset($dates[$item->invoice_id]) || ! isset($history['dates'][$key][$dates[$item->invoice_id]])) {
                    $unmatched[$key] = true;

                    continue;
                }
                $units[$key] = ($units[$key] ?? 0) + (int) $item->quantity;
            }
        }, 'i.id', 'id');

        return [$units, $unmatched];
    }

    private function sort(array &$rows, string $metric, bool $ascending): void
    {
        usort($rows, static function ($a, $b) use ($metric, $ascending) {
            $missing = ($a[$metric] === null) <=> ($b[$metric] === null);
            if ($missing) {
                return $missing;
            }

            return ($ascending ? $a[$metric] <=> $b[$metric] : $b[$metric] <=> $a[$metric])
                ?: $a['product_id'] <=> $b['product_id'] ?: $a['variant_id'] <=> $b['variant_id'];
        });
    }
}
