<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\PreinvoiceDraftReservation;
use App\Models\PreinvoiceOrder;
use App\Models\WarehouseSalesLimitRule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Reassess increases before any stock or invoice line changes, in the correction transaction. */
final class InvoiceSalesQuota
{
    public function __construct(
        private readonly WarehouseSalesLimits $limits,
        private readonly WeeklySalesQuotaPeriod $periods,
        private readonly SalesLimitUsage $usage,
    ) {}

    /** Match submission's lock order. Seller corrections also call this before their outer invoice lock. */
    public function lockRule(): ?WarehouseSalesLimitRule
    {
        app(InventoryCountFreezeService::class)->fence();
        if (!Schema::hasColumn('warehouse_sales_limit_rules', 'enabled_at')) {
            return null;
        }

        // Avoid loading the entire saved catalogue for a correction.
        return WarehouseSalesLimitRule::query()->whereNotNull('enabled_at')->whereNull('archived_at')
            ->where('settings->level', WeeklySalesQuotaPeriod::LEVEL)
            ->orderBy('id')->lockForUpdate()->get(['id', 'settings'])
            ->first(fn ($rule) => WeeklySalesQuotaPeriod::hasStarted($rule->settings));
    }

    public function check(?WarehouseSalesLimitRule $rule, Invoice $invoice, Collection $before, Collection $after): void
    {
        if (!$rule || $invoice->external_order_id) {
            return;
        }

        // Both maps are grouped by verified variant and source, using the locked invoice lines.
        // A missing source and an explicit central source consume the same quota.
        $central = (int) DB::table('warehouses')->where('type', 'central')->value('id');
        $old = $this->centralQuantities($before, $central);
        $new = $this->centralQuantities($after, $central);
        $increased = array_filter($new, fn ($qty, $id) => $qty > ($old[$id] ?? 0), ARRAY_FILTER_USE_BOTH);
        if (!$increased) {
            return;
        }

        $order = PreinvoiceOrder::query()->whereKey($invoice->preinvoice_order_id)->lockForUpdate()->first();
        if ($order?->external_order_id) {
            return;
        }
        // Same attribution and legacy fallbacks as SalesLimitUsage. Never re-stamp a converted order.
        $submittedAt = $order?->getRawOriginal('sales_limit_submitted_at');
        if (!$submittedAt && $order) {
            $submittedAt = DB::table('preinvoice_draft_reservations')->where('preinvoice_order_id', $order->id)
                ->where('reservation_scope', PreinvoiceDraftReservation::SCOPE_OFFICIAL)
                ->orderByDesc('created_at')->lockForUpdate()->value('created_at');
        }
        $submittedAt ??= $invoice->getRawOriginal('created_at') ?? $order?->getRawOriginal('created_at');
        if ($submittedAt && $submittedAt < $rule->settings['weekly_starts_at']) {
            return;
        }

        $catalogue = $this->limits->weeklyRows(array_keys($increased));
        if (!$catalogue['rows']) {
            return;
        }
        $customerId = (int) ($invoice->customer_id ?? $order?->customer_id);
        if (!$order || !$submittedAt || !$customerId) {
            throw ValidationException::withMessages(['items' => 'برای بررسی سهمیه، پیش‌فاکتور، زمان ارسال و مشتری معتبر لازم است.']);
        }

        $rows = $this->limits->withCurrentStock($rule->settings, $catalogue, true)['rows'];
        $quantities = [];
        foreach ($rows as &$row) {
            $quantities[$row['key']] = $increased[$row['variant_id']];
            // The invoice's original quantity has already left free stock.
            $row['free_stock'] = $row['stock'];
            $row['stock'] += $old[$row['variant_id']] ?? 0;
        }
        unset($row);

        // Replace this invoice once in its original week. A consumed exception cannot cover a larger invoice.
        $results = $this->periods->assess($rule, $rows, $quantities, $customerId, (int) $order->id, $this->usage, true, $submittedAt);
        foreach ($results as $result) {
            if ($result['result'] === 'normal') {
                continue;
            }
            $name = SalesLimitGuard::displayItemName($result);
            $message = match ($result['result']) {
                'stock' => "موجودی آزاد برای افزایش تعداد «{$name}» کافی نیست.",
                'approval_required' => "افزایش تعداد «{$name}» از سهمیه عادی هفته بیشتر است. برای تعداد اضافه پیش‌فاکتور جدید و درخواست افزایش سهمیه ثبت کنید.",
                default => "افزایش تعداد «{$name}» از سقف نهایی سهمیه هفتگی مشتری بیشتر است.",
            };
            throw ValidationException::withMessages([
                'items' => $message,
                'sales_quota' => 'SALES_QUOTA_'.strtoupper($result['result']),
            ]);
        }
    }

    private function centralQuantities(Collection $bySource, int $central): array
    {
        $quantities = [];
        foreach ($bySource as $key => $quantity) {
            [$variantId, $source] = array_map('intval', explode(':', $key));
            if ($variantId && (!$source || $source === $central)) {
                $quantities[$variantId] = ($quantities[$variantId] ?? 0) + $quantity;
            }
        }
        return $quantities;
    }
}
