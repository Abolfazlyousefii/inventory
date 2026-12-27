<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\PreinvoiceOrder;
use App\Models\User;
use App\Support\PageAccessCatalog;
use App\Support\SalesWorkflow;
use Illuminate\Support\Facades\Schema;

final class SalesQueueCounts
{
    /** @return array<string, int> Non-empty queues visible to this user. */
    public function forUser(?User $user): array
    {
        if (! SalesWorkflow::enabled() || ! $user?->is_active || ! $user->can_access_erp) {
            return [];
        }

        $manager = SalesWorkflow::canReview($user, 'manager');
        $finance = SalesWorkflow::canReview($user, 'finance');
        $statuses = [];
        if ($finance) {
            $statuses['finance'] = [Invoice::STATUS_PENDING_FINANCE_REAPPROVAL];
        }
        if (PageAccessCatalog::userCanRoute($user, 'vouchers.sales.queue')) {
            $statuses['collection'] = \App\Support\CollectionQueue::activeStatuses();
        }
        if (PageAccessCatalog::userCanRoute($user, 'warehouse.shipping.index')) {
            $statuses['shipping'] = [Invoice::STATUS_READY_TO_SHIP];
        }

        if ((! $manager && ! $statuses)
            || ! Schema::hasColumns('invoices', $manager ? ['status', 'preinvoice_order_id'] : ['status'])) {
            return [];
        }

        $counts = [];
        if (($manager || $finance) && Schema::hasColumns('preinvoice_orders', [
            'status', 'sales_stage', 'stock_frozen_until', 'stock_released_at',
        ])) {
            // Finance still reviews older, unstaged drafts alongside new agreements.
            $orders = PreinvoiceOrder::query()
                ->when($manager, fn ($q) => $q->where(fn ($review) => $review->awaitingSalesReview('manager')))
                ->when($finance, fn ($q) => $q->orWhere(fn ($review) => $review
                    ->where('status', PreinvoiceOrder::STATUS_PENDING_FINANCE)
                    ->where(fn ($stage) => $stage->whereNull('sales_stage')->orWhere('sales_stage', 'finance'))
                    ->where(fn ($expiry) => $expiry->whereNull('stock_frozen_until')->orWhere('stock_frozen_until', '>', now()))))
                ->groupBy('sales_stage')->selectRaw('sales_stage, COUNT(*) AS qty')->get();
            foreach ($orders as $row) {
                $key = $row->sales_stage ?? 'finance';
                $counts[$key] = ($counts[$key] ?? 0) + (int) $row->qty;
            }
        }

        if ($statuses) {
            $query = Invoice::query()->whereIn('status', array_merge(...array_values($statuses)));
            $warehouse = [...($statuses['collection'] ?? []), ...($statuses['shipping'] ?? [])];
            if ($warehouse && Schema::hasColumns('invoices', ['cancelled_at', 'shipped_at'])) {
                $query->where(fn ($eligible) => $eligible->whereNotIn('status', $warehouse)
                    ->orWhere(fn ($active) => $active->whereNull('cancelled_at')->whereNull('shipped_at')));
            }
            $invoices = $query->groupBy('status')->selectRaw('status, COUNT(*) AS qty')->pluck('qty', 'status');
            foreach ($statuses as $key => $group) {
                $counts[$key] = ($counts[$key] ?? 0) + (int) $invoices->only($group)->sum();
            }
        }

        return array_filter($counts);
    }
}
