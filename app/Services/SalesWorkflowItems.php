<?php

namespace App\Services;

use App\Models\PreinvoiceOrder;
use App\Models\User;
use App\Support\ReservationSideEffects;
use App\Support\SalesWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SalesWorkflowItems
{
    public function __construct(
        private readonly PreinvoiceReservationService $reservations,
        private readonly AutomaticBundleAvailabilityService $bundles,
        private readonly SalesLimitGuard $quotas,
    ) {}

    /** Maximum editable quantity, including the item's existing reservation. */
    public function limits(PreinvoiceOrder $order): array
    {
        $order->loadMissing('items.product', 'items.variant');
        $quotas = $this->quotas->lineLimits($order);
        // A queue view must never create a warehouse or release another cart's hold.
        // Read ordinary stock in one pass. Approval always rechecks under row locks.
        $central = DB::table('warehouses')->where('type', 'central')->where('is_active', true)->value('id');
        $stock = DB::table('warehouse_stocks as s')->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->where('w.is_active', true)
            ->whereIntegerInRaw('s.product_variant_id', $order->items->pluck('variant_id')->all())
            ->get(['s.warehouse_id', 's.product_id', 's.product_variant_id', 's.quantity'])
            ->keyBy(fn ($row) => $row->warehouse_id.':'.$row->product_id.':'.$row->product_variant_id);
        $limits = [];
        foreach ($order->items as $item) {
            $warehouse = $item->source_warehouse_id ?: $central;
            $free = 0;
            if ($item->product?->allowsErpSales() && $item->variant?->is_active && $item->variant?->sales_enabled) {
                $free = !$item->source_warehouse_id && $item->product->is_bundle && $item->product->bundle_stock_mode === 'automatic'
                    ? $this->bundles->available($item->variant_id)
                    : (int) ($stock->get($warehouse.':'.$item->product_id.':'.$item->variant_id)?->quantity ?? 0);
            }
            $limits[$item->id] = [
                'available' => max(0, $free) + $item->quantity,
                'quota' => $quotas[$item->id] ?? null,
            ];
        }

        return $limits;
    }

    public function previewIncreases(PreinvoiceOrder $order, array $quantities): void
    {
        $this->quotas->checkManagerIncrease($order, $quantities, false);
    }

    /** The manager action owns the enclosing transaction, authorization, history and payment plan. */
    public function sync(PreinvoiceOrder $order, array $quantities, User $actor): PreinvoiceOrder
    {
        return ReservationSideEffects::transaction(function () use ($order, $quantities, $actor) {
            $order = PreinvoiceOrder::query()->lockForUpdate()->findOrFail($order->id);
            if (!SalesWorkflow::enabled() || $order->sales_stage !== 'manager'
                || $order->status !== PreinvoiceOrder::STATUS_PENDING_FINANCE || $order->invoice()->exists()
                || $order->stock_released_at || !$order->stock_frozen_until?->isFuture()) {
                throw ValidationException::withMessages(['preinvoice' => 'سند در صف مدیر فروش نیست یا مهلت رزرو آن پایان یافته است.']);
            }

            $items = $order->items()->with([
                'product' => fn ($query) => $query->orderBy('id')->lockForUpdate(),
                'variant' => fn ($query) => $query->orderBy('id')->lockForUpdate(),
            ])->orderBy('id')->lockForUpdate()->get();
            $order->setRelation('items', $items);
            if ($items->isEmpty() || count($quantities) !== $items->count() || array_diff($items->modelKeys(), array_keys($quantities))) {
                throw ValidationException::withMessages(['quantities' => 'ردیف‌های سند تغییر کرده‌اند. صفحه را دوباره باز کنید.']);
            }
            foreach ($items as $item) {
                $qty = $quantities[$item->id];
                if ((!is_int($qty) && !is_string($qty)) || !preg_match('/^[1-9][0-9]{0,8}$/D', (string) $qty)) {
                    throw ValidationException::withMessages(["quantities.{$item->id}" => 'تعداد هر ردیف باید عدد صحیح و مثبت باشد.']);
                }
            }
            $this->quotas->checkManagerIncrease($order, $quantities, true);
            $this->reservations->assertFinanceApprovable($order, $actor);
            $changed = false;
            foreach ($items as $item) {
                $qty = $quantities[$item->id];
                $delta = (int) $qty - (int) $item->quantity;
                if (!$delta) {
                    continue;
                }
                if ($delta > 0 && (!$item->product?->allowsErpSales() || !$item->variant?->is_active || !$item->variant?->sales_enabled)) {
                    throw ValidationException::withMessages(["quantities.{$item->id}" => 'تعداد کالای غیرفعال یا غیرقابل فروش را نمی‌توان افزایش داد.']);
                }
                // Only the seller's quota may be exceeded. The inventory and expiry checks still apply.
                $this->reservations->adjustOfficialReservationDelta($order, $item, $delta, $actor);
                $item->forceFill([
                    'quantity' => (int) $qty,
                    'line_discount_amount' => 0,
                    'line_total' => (int) $qty * $item->price,
                ])->save();
                $changed = true;
            }
            if ($changed) {
                $order->forceFill(['items_updated_by' => $actor->id, 'items_updated_at' => now()])->save();
                $this->reservations->assertFinanceApprovable($order, $actor);
            }

            return $order;
        });
    }
}
