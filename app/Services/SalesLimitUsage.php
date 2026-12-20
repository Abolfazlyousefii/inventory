<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\PreinvoiceDraftReservation;
use App\Models\PreinvoiceOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Counts commitments once, first as submitted orders and then as their actual invoice lines. */
final class SalesLimitUsage
{
    /**
     * A party's quota is never pooled with anyone else's. Callers enforcing a limit
     * must lock the corresponding rules in a consistent order in their transaction
     * before requesting locking reads here.
     *
     * @return array{spent:int,remaining:int,by_key:array<string,array{spent:int,remaining:int}>,date_from:?string,date_to:?string}
     */
    public function calculate(
        array $settings,
        array $snapshot,
        ?int $partyId = null,
        ?int $exceptOrderId = null,
        ?string $asOf = null,
        bool $lock = false,
    ): array {
        $now = CarbonImmutable::now(config('app.timezone'));
        $date = $asOf === null ? $now : CarbonImmutable::parse($asOf, $now->timezone);
        $instant = $asOf !== null && strlen($asOf) === 10
            ? ($date->isSameDay($now) ? $now : $date->endOfDay())
            : $date;
        $scope = $settings['scope'];
        $daily = ($settings['period'] ?? 'day') === 'day' && $scope !== 'document';
        $from = $daily ? $date->toDateString() : ($settings['date_from'] ?? null);
        $to = $daily ? $date->toDateString() : ($settings['date_to'] ?? null);
        $eligible = $scope === 'company' || (in_array($scope, ['seller', 'customer'], true) && $partyId > 0);
        if ($daily && (($settings['date_from'] ?? null) > $from
            || (isset($settings['date_to']) && $settings['date_to'] < $to))) {
            $eligible = false;
        }

        $rows = $snapshot['rows'];
        $used = [];
        foreach ($rows as $row) {
            $used[$row['key']] = 0;
        }
        if ($eligible && $rows && $from && $to) {
            $lines = $this->lines($rows, $scope, $partyId, $exceptOrderId, $from, $to, $instant, $lock);
            foreach ($lines as $line) {
                $key = $line->product_id.':'.($line->variant_id ?? 0);
                if (isset($used[$key])) {
                    $used[$key] += (int) $line->quantity;
                }
            }
        }

        $spent = array_sum($used);
        $shared = $settings['allocation'] === 'shared';
        $remaining = $shared ? max(0, $snapshot['limit'] - $spent) : 0;
        $byKey = [];
        foreach ($rows as $row) {
            $quantity = $used[$row['key']];
            $available = $shared ? min((int) $row['stock'], $remaining) : max(0, $row['limit'] - $quantity);
            $byKey[$row['key']] = ['spent' => $quantity, 'remaining' => $available];
            if (!$shared) {
                $remaining += $available;
            }
        }

        return ['spent' => $spent, 'remaining' => $remaining, 'by_key' => $byKey, 'date_from' => $from, 'date_to' => $to];
    }

    private function lines(
        array $rows,
        string $scope,
        ?int $partyId,
        ?int $exceptOrderId,
        string $from,
        string $to,
        CarbonImmutable $instant,
        bool $lock,
    ): iterable {
        // A temporary cart reservation can predate submission by a day. For legacy
        // orders use the latest official issue, even if it has since been converted.
        $reservation = DB::table('preinvoice_draft_reservations as r')
            ->select('r.created_at')
            ->whereColumn('r.preinvoice_order_id', 'po.id')
            ->where('r.reservation_scope', PreinvoiceDraftReservation::SCOPE_OFFICIAL)
            ->orderByDesc('r.created_at')->limit(1);
        if ($lock) {
            $reservation->lockForUpdate();
        }
        $submitted = Schema::hasColumn('preinvoice_orders', 'sales_limit_submitted_at')
            ? 'po.sales_limit_submitted_at, ' : '';
        $dateFilter = 'DATE(COALESCE('.$submitted.'('.$reservation->toSql().'), i.created_at, po.created_at)) BETWEEN ? AND ?';
        $centralId = DB::table('warehouses')->where('type', 'central')->value('id');
        $products = $variants = $simple = [];
        foreach ($rows as $row) {
            $products[(int) $row['product_id']] = true;
            if ($row['variant_id'] ?? null) {
                $variants[] = (int) $row['variant_id'];
            } else {
                $simple[] = (int) $row['product_id'];
            }
        }

        $pending = DB::table('preinvoice_order_items as l')
            ->join('preinvoice_orders as po', 'po.id', '=', 'l.preinvoice_order_id')
            ->leftJoin('invoices as i', 'i.preinvoice_order_id', '=', 'po.id')
            ->whereNull('i.id')
            ->whereIn('po.status', PreinvoiceOrder::reservationHoldingStatuses())
            ->whereNull('po.stock_released_at')
            ->where(fn (Builder $q) => $q->whereNull('po.stock_frozen_until')->orWhere('po.stock_frozen_until', '>', $instant));
        $issued = DB::table('invoice_items as l')
            ->join('invoices as i', 'i.id', '=', 'l.invoice_id')
            ->join('preinvoice_orders as po', 'po.id', '=', 'i.preinvoice_order_id')
            ->whereNotIn('i.status', Invoice::cancelledStatuses())
            ->whereNull('i.cancelled_at')
            ->where(fn (Builder $q) => $q->whereNull('i.external_order_id')->orWhere('i.external_order_id', 0));

        foreach ([$pending, $issued] as $query) {
            $query->select('l.product_id', 'l.variant_id', 'l.quantity')
                // Legacy invoice_items has a product FK index but no standalone
                // variant index. Avoid scanning every document for a single SKU.
                ->whereIntegerInRaw('l.product_id', array_keys($products))
                ->where('l.quantity', '>', 0)
                ->where(fn (Builder $q) => $q->whereNull('po.external_order_id')->orWhere('po.external_order_id', 0))
                ->where(fn (Builder $q) => $q->whereNull('l.source_warehouse_id')
                    ->orWhere('l.source_warehouse_id', 0)->orWhere('l.source_warehouse_id', $centralId))
                ->where(function (Builder $q) use ($variants, $simple) {
                    if ($variants) {
                        $q->whereIntegerInRaw('l.variant_id', $variants);
                    }
                    if ($simple) {
                        $q->orWhere(fn (Builder $q) => $q->whereIntegerInRaw('l.product_id', $simple)
                            ->where(fn (Builder $q) => $q->whereNull('l.variant_id')->orWhere('l.variant_id', 0)));
                    }
                })
                ->whereRaw($dateFilter, [...$reservation->getBindings(), $from, $to]);
            if ($exceptOrderId !== null) {
                $query->where('po.id', '!=', $exceptOrderId);
            }
            if ($scope === 'seller') {
                $query->whereRaw(Invoice::effectiveSellerSql('i', 'po').' = ?', [$partyId]);
            } elseif ($scope === 'customer') {
                $query->whereRaw('COALESCE(i.customer_id, po.customer_id) = ?', [$partyId]);
            }
        }

        if ($lock) {
            // InnoDB current reads, including the subquery above. Summing a derived
            // table under FOR UPDATE could instead see a stale repeatable-read snapshot.
            yield from $pending->lockForUpdate()->cursor();
            yield from $issued->lockForUpdate()->cursor();
            return;
        }

        // One statement keeps a concurrent conversion from appearing on both sides.
        yield from DB::query()->fromSub($pending->unionAll($issued), 'sales')
            ->selectRaw('product_id, variant_id, SUM(quantity) as quantity')
            ->groupBy('product_id', 'variant_id')->cursor();
    }
}
