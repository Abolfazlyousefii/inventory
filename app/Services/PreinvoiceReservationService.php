<?php

namespace App\Services;

use App\Models\PreinvoiceDraftReservation;
use App\Models\PreinvoiceOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Services\NotificationService;
use App\Support\ActivityLogger;
use App\Support\ReservationSideEffects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PreinvoiceReservationService
{
    public function __construct(
        private InventoryReservationReleaseService $inventoryRelease,
        private ReservationClassificationService $classification,
    ) {}

    public function expireOverdueReservations(): array
    {
        $temporaryResult = $this->expireTemporaryOnlineReservations();

        $orderIds = PreinvoiceOrder::query()
            ->where('status', PreinvoiceOrder::STATUS_PENDING_FINANCE)
            ->whereNull('stock_released_at')
            ->whereNotNull('stock_frozen_until')
            ->where('stock_frozen_until', '<=', now())
            ->whereDoesntHave('invoice')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $expiredOrders = 0;
        $releasedReservations = 0;
        $releasedQuantity = 0;

        foreach ($orderIds as $orderId) {
            $order = PreinvoiceOrder::query()->whereKey($orderId)->first();
            if (! $order) {
                continue;
            }

            $result = $this->expirePreinvoiceReservations($order);
            if (($result['expired'] ?? false) === true) {
                $expiredOrders++;
                $releasedReservations += (int) ($result['released_reservations'] ?? 0);
                $releasedQuantity += (int) ($result['released_quantity'] ?? 0);
            }
        }

        return [
            'expired_orders' => $expiredOrders,
            'released_reservations' => $releasedReservations + (int) $temporaryResult['released_reservations'],
            'released_quantity' => $releasedQuantity + (int) $temporaryResult['released_quantity'],
            'released_temporary_reservations' => (int) $temporaryResult['released_reservations'],
        ];
    }


    public function expireTemporaryOnlineReservations(): array
    {
        return ReservationSideEffects::transaction(function () {
            $reservations = PreinvoiceDraftReservation::query()
                ->whereNull('preinvoice_order_id')
                ->whereNull('converted_at')
                ->where('reservation_scope', 'temporary_online')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->whereNull('released_at')
                ->where('quantity', '>', 0)
                ->lockForUpdate()
                ->get();

            $releasedReservations = 0;
            $releasedQuantity = 0;

            foreach ($reservations as $reservation) {
                $reservation->load(['order.invoice', 'activeDrafts']);
                $classification = $this->classification->classify($reservation, now());
                if ($classification['state'] !== ReservationClassificationService::STATE_TEMPORARY_STALE_RELEASABLE) {
                    continue;
                }

                $quantity = (int) $reservation->quantity;
                $this->releaseStockForReservation((int) $reservation->product_id, (int) $reservation->variant_id, $quantity, $reservation->source_warehouse_id);
                $reservation->forceFill([
                    'released_at' => now(),
                    'released_by' => null,
                    'release_reason' => 'temporary_online_expired',
                    'release_note' => 'رزرو موقت آنلاین منقضی شد.',
                ])->save();
                ReservationSideEffects::touchProduct((int) $reservation->product_id);

                $releasedReservations++;
                $releasedQuantity += $quantity;
            }

            return [
                'released_reservations' => $releasedReservations,
                'released_quantity' => $releasedQuantity,
            ];
        });
    }

    public function expirePreinvoiceReservations(PreinvoiceOrder $order, ?User $actor = null, string $reason = 'expired'): array
    {
        return ReservationSideEffects::transaction(function () use ($order, $actor, $reason) {
            $lockedOrder = PreinvoiceOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            // A candidate may have been resubmitted or released while waiting for this lock.
            if ($lockedOrder->status !== PreinvoiceOrder::STATUS_PENDING_FINANCE
                || $lockedOrder->stock_released_at !== null
                || $lockedOrder->stock_frozen_until === null
                || $lockedOrder->stock_frozen_until->isFuture()
                || $lockedOrder->invoice()->exists()) {
                return ['expired' => false, 'released_reservations' => 0, 'released_quantity' => 0];
            }

            $reservations = PreinvoiceDraftReservation::query()
                ->where('preinvoice_order_id', $lockedOrder->id)
                ->where('reservation_scope', 'official')
                ->whereNull('released_at')
                ->whereNull('release_reason')
                ->where('quantity', '>', 0)
                ->lockForUpdate()
                ->get();

            $releasedReservations = 0;
            $releasedQuantity = 0;

            foreach ($reservations as $reservation) {
                $result = $this->releaseReservation($reservation, $actor, $reason, 'رزرو رسمی پیش‌فاکتور منقضی شد.');
                if (($result['released'] ?? false) === true) {
                    $releasedReservations++;
                    $releasedQuantity += (int) ($result['quantity'] ?? 0);
                }
            }

            if ($lockedOrder->status === PreinvoiceOrder::STATUS_PENDING_FINANCE) {
                $oldStatus = $lockedOrder->status;
                $lockedOrder->forceFill([
                    'status' => PreinvoiceOrder::STATUS_RESERVATION_EXPIRED,
                    'stock_released_at' => now(),
                    'stock_frozen_until' => null,
                ])->save();

                $lockedOrder->reviews()->create([
                    'user_id' => $actor?->id,
                    'action' => 'reservation_expired',
                    'reason' => 'رزرو موجودی پیش‌فاکتور منقضی و آزاد شد.',
                    'before_items' => ['status' => $oldStatus],
                    'after_items' => ['status' => PreinvoiceOrder::STATUS_RESERVATION_EXPIRED, 'released_quantity' => $releasedQuantity, 'released_reservations' => $releasedReservations],
                ]);

                ActivityLogger::log('reservation_expired', $lockedOrder->fresh(), 'رزرو موجودی پیش‌فاکتور منقضی و آزاد شد.', [
                    'old_status' => $oldStatus,
                    'new_status' => PreinvoiceOrder::STATUS_RESERVATION_EXPIRED,
                    'released_reservations' => $releasedReservations,
                    'released_quantity' => $releasedQuantity,
                    'actor_id' => $actor?->id,
                ]);

                if (! empty($lockedOrder->created_by)) {
                    app(NotificationService::class)->notifyUserAfterCommit(
                        (int) $lockedOrder->created_by,
                        'preinvoice_reservation_expired',
                        'نیاز به بررسی مجدد پیش‌فاکتور',
                        "زمان رزرو پیش‌فاکتور {$lockedOrder->uuid} به پایان رسیده است.\nموجودی اقلام را بررسی و سند را مجدداً ثبت کنید.",
                        route('preinvoice.my.index', ['tab' => 'active']),
                        ['level' => 'warning', 'priority' => 'urgent', 'notifiable_type' => PreinvoiceOrder::class, 'notifiable_id' => $lockedOrder->id, 'unique_key' => "preinvoice_reservation_expired:{$lockedOrder->id}:{$lockedOrder->created_by}"]
                    );
                }

                Log::info('Preinvoice reservation expired.', [
                    'preinvoice_order_id' => $lockedOrder->id,
                    'uuid' => $lockedOrder->uuid,
                    'released_reservations' => $releasedReservations,
                    'released_quantity' => $releasedQuantity,
                ]);
            }

            return [
                'expired' => $lockedOrder->status === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED,
                'released_reservations' => $releasedReservations,
                'released_quantity' => $releasedQuantity,
            ];
        });
    }

    public function releaseReservation(PreinvoiceDraftReservation $reservation, ?User $actor, string $reason, ?string $note = null): array
    {
        return ReservationSideEffects::transaction(function () use ($reservation, $actor, $reason, $note) {
            $lockedReservation = PreinvoiceDraftReservation::query()
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedReservation->released_at !== null || $lockedReservation->release_reason === 'consumed' || (int) $lockedReservation->quantity <= 0) {
                return ['released' => false, 'quantity' => 0];
            }

            $order = PreinvoiceOrder::query()
                ->whereKey((int) $lockedReservation->preinvoice_order_id)
                ->lockForUpdate()
                ->first();

            if (! $order || ! in_array($order->status, [PreinvoiceOrder::STATUS_PENDING_FINANCE, PreinvoiceOrder::STATUS_RESERVATION_EXPIRED], true)) {
                return ['released' => false, 'quantity' => 0];
            }

            if ($order->status === PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE || $order->invoice()->exists()) {
                return ['released' => false, 'quantity' => 0];
            }

            if ($lockedReservation->reservation_scope !== 'official') {
                return ['released' => false, 'quantity' => 0];
            }

            $quantity = (int) $lockedReservation->quantity;
            $this->releaseStockForReservation(
                (int) $lockedReservation->product_id,
                (int) $lockedReservation->variant_id,
                $quantity,
                $lockedReservation->source_warehouse_id
            );

            $lockedReservation->forceFill([
                'released_at' => now(),
                'released_by' => $actor?->id,
                'release_reason' => $reason,
                'release_note' => $note,
            ])->save();
            ReservationSideEffects::touchProduct((int) $lockedReservation->product_id);

            return ['released' => true, 'quantity' => $quantity];
        });
    }


    public function releaseOfficialReservationsForOrder(PreinvoiceOrder $order, string $reason, ?string $note = null, ?User $actor = null): array
    {
        return ReservationSideEffects::transaction(function () use ($order, $reason, $note, $actor) {
            $lockedOrder = PreinvoiceOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($lockedOrder->status === PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE || $lockedOrder->invoice()->exists()) {
                return ['released_reservations' => 0, 'released_quantity' => 0];
            }

            $reservations = PreinvoiceDraftReservation::query()
                ->where('preinvoice_order_id', $lockedOrder->id)
                ->where('reservation_scope', 'official')
                ->whereNull('released_at')
                ->whereNull('release_reason')
                ->where('quantity', '>', 0)
                ->lockForUpdate()
                ->get();

            $releasedReservations = 0;
            $releasedQuantity = 0;

            foreach ($reservations as $reservation) {
                $result = $this->releaseReservation($reservation, $actor, $reason, $note);
                if (($result['released'] ?? false) === true) {
                    $releasedReservations++;
                    $releasedQuantity += (int) ($result['quantity'] ?? 0);
                }
            }

            return ['released_reservations' => $releasedReservations, 'released_quantity' => $releasedQuantity];
        });
    }

    public function consumeOfficialReservationsForOrder(PreinvoiceOrder $order, ?User $actor = null): array
    {
        return ReservationSideEffects::transaction(function () use ($order, $actor) {
            $lockedOrder = PreinvoiceOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $reservations = PreinvoiceDraftReservation::query()
                ->where('preinvoice_order_id', $lockedOrder->id)
                ->where('reservation_scope', 'official')
                ->whereNull('released_at')
                ->whereNull('release_reason')
                ->where('quantity', '>', 0)
                ->lockForUpdate()
                ->get();

            if ($reservations->isEmpty()) {
                throw ValidationException::withMessages(['preinvoice' => 'رزرو فعال برای این پیش‌فاکتور وجود ندارد.']);
            }

            foreach ($reservations as $reservation) {
                $this->inventoryRelease->releaseConvertedReservation($reservation, $actor);
            }

            return ['consumed_reservations' => $reservations->count(), 'consumed_quantity' => (int) $reservations->sum('quantity')];
        });
    }


    public function adjustOfficialReservationDelta(PreinvoiceOrder $order, $item, int $delta, ?User $actor = null): void
    {
        ReservationSideEffects::run(function () use ($order, $item, $delta, $actor) {
            $manager = $order->sales_stage === 'manager';
            $releasedReason = $manager ? 'manager_quantity_decreased' : 'finance_quantity_decreased';
            $releasedNote = $manager ? 'کاهش تعداد توسط مدیر فروش.' : 'کاهش تعداد توسط مالی.';
            if ($delta === 0) {
                return;
            }

            $productId = (int) $item->product_id;
            $variantId = (int) $item->variant_id;
            $source = $item->source_warehouse_id;

            if ($delta > 0) {
                app(WeeklySalesQuotaPeriod::class)->assertOfficialIncreaseAllowed($variantId, $source ? (int) $source : null, (bool) $order->external_order_id, $order);
                $variant = ProductVariant::query()->whereKey($variantId)->lockForUpdate()->firstOrFail();
                $available = app(PreinvoiceBundleStockService::class)->free($productId, $variantId, $source);
                if ($delta > $available) {
                    $name = trim(($variant->product?->name ?? $item->product?->name ?? 'نامشخص') . ' / ' . ($variant->variant_name ?? '—'));
                    throw ValidationException::withMessages([
                        'items.' . $item->id . '.quantity' => "موجودی کافی نیست. کالا: {$name} | موجودی آزاد: {$available} | مقدار درخواستی اضافه: {$delta}",
                    ]);
                }

                app(PreinvoiceBundleStockService::class)->reserve($productId, $variantId, $delta, $source);

                PreinvoiceDraftReservation::query()->create([
                    'token' => $manager ? (string) \Illuminate\Support\Str::uuid() : 'finance-edit-' . $order->id . '-' . $item->id . '-' . now()->timestamp,
                    'user_id' => $actor?->id,
                    'preinvoice_order_id' => $order->id,
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'quantity' => $delta,
                    'source_warehouse_id' => $source,
                    'expires_at' => $order->stock_frozen_until,
                    'last_seen_at' => now(),
                    'reservation_scope' => 'official',
                ]);
                ReservationSideEffects::touchProduct($productId);
                return;
            }

            $remaining = abs($delta);
            $reservations = PreinvoiceDraftReservation::query()
                ->where('preinvoice_order_id', $order->id)
                ->where('reservation_scope', 'official')
                ->where('product_id', $productId)
                ->where('variant_id', $variantId)
                ->where('source_warehouse_id', $source)
                ->whereNull('released_at')
                ->whereNull('release_reason')
                ->where('quantity', '>', 0)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->get();

            foreach ($reservations as $reservation) {
                if ($remaining <= 0) {
                    break;
                }
                $take = min($remaining, (int) $reservation->quantity);
                $this->releaseStockForReservation($productId, $variantId, $take, $reservation->source_warehouse_id);
                if ($take === (int) $reservation->quantity) {
                    $reservation->forceFill(['released_at' => now(), 'released_by' => $actor?->id, 'release_reason' => $releasedReason, 'release_note' => $releasedNote])->save();
                } else {
                    $reservation->forceFill(['quantity' => (int) $reservation->quantity - $take])->save();
                    PreinvoiceDraftReservation::query()->create([
                        'token' => $manager ? (string) \Illuminate\Support\Str::uuid() : 'finance-release-' . $reservation->id . '-' . now()->timestamp,
                        'user_id' => $reservation->user_id,
                        'preinvoice_order_id' => $order->id,
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'quantity' => $take,
                        'source_warehouse_id' => $reservation->source_warehouse_id,
                        'expires_at' => $reservation->expires_at,
                        'last_seen_at' => now(),
                        'released_at' => now(),
                        'released_by' => $actor?->id,
                        'release_reason' => $releasedReason,
                        'release_note' => $releasedNote,
                        'reservation_scope' => 'official',
                        'reservation_tier' => $reservation->reservation_tier,
                    ]);
                }
                $remaining -= $take;
            }

            if ($remaining > 0) {
                throw ValidationException::withMessages(['items.' . $item->id . '.quantity' => 'رزرو کافی برای آزادسازی کاهش تعداد وجود ندارد.']);
            }
            ReservationSideEffects::touchProduct($productId);
        });
    }

    public function expireOrderIfFrozenUntilPassed(PreinvoiceOrder $order): bool
    {
        if ($order->stock_frozen_until === null || $order->stock_frozen_until->isFuture()) {
            return false;
        }

        return (bool) ($this->expirePreinvoiceReservations($order, null)['expired'] ?? false);
    }

    public function assertFinanceApprovable(PreinvoiceOrder $order, ?User $actor = null, bool $allowReviewing = false): void
    {
        foreach($order->items()->pluck('product_id')->unique() as $id)app(InventoryCountFreezeService::class)->assertProduct((int)$id);
        if (in_array($order->status, [
            PreinvoiceOrder::STATUS_RESERVATION_EXPIRED,
            PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE,
            PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE,
            PreinvoiceOrder::STATUS_RETURNED_TO_SALES,
            PreinvoiceOrder::STATUS_DRAFT,
        ], true)) {
            throw ValidationException::withMessages(['preinvoice' => $order->status === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED ? $this->expiredMessage() : 'این پیش‌فاکتور در وضعیت مجاز برای تایید مالی نیست.']);
        }

        $allowedStatuses = [PreinvoiceOrder::STATUS_PENDING_FINANCE, PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE];
        if ($allowReviewing) $allowedStatuses[] = PreinvoiceOrder::STATUS_FINANCE_REVIEWING;
        if (! in_array($order->status, $allowedStatuses, true)) {
            throw ValidationException::withMessages(['preinvoice' => 'این پیش‌فاکتور در صف مالی نیست.']);
        }

        $activeReservations = PreinvoiceDraftReservation::query()
            ->where('preinvoice_order_id', $order->id)
            ->where('reservation_scope', 'official')
            ->whereNull('released_at')
            ->whereNull('release_reason')
            ->where('quantity', '>', 0)
            ->lockForUpdate()
            ->get();

        if ($activeReservations->isEmpty()) {
            throw ValidationException::withMessages(['preinvoice' => 'رزرو فعال برای این پیش‌فاکتور وجود ندارد.']);
        }

        $isVip = $activeReservations->contains(fn (PreinvoiceDraftReservation $reservation) => $reservation->reservation_tier === 'vip');
        $expired = $activeReservations
            ->filter(fn (PreinvoiceDraftReservation $reservation) =>
                $reservation->expires_at !== null
                && $reservation->expires_at->lte(now())
            )
            ->isNotEmpty();

        if ($expired) {
            $this->expirePreinvoiceReservations($order, $actor);
            throw ValidationException::withMessages(['preinvoice' => $this->expiredMessage()]);
        }

        $order->loadMissing('items');
        $required = $order->items
            ->groupBy(fn ($item) => ((int) $item->product_id).':'.((int) $item->variant_id).':'.((int) ($item->source_warehouse_id ?? 0)))
            ->map(fn ($items) => (int) $items->sum('quantity'));
        $reserved = $activeReservations
            ->groupBy(fn (PreinvoiceDraftReservation $reservation) => ((int) $reservation->product_id).':'.((int) $reservation->variant_id).':'.((int) ($reservation->source_warehouse_id ?? 0)))
            ->map(fn ($reservations) => (int) $reservations->sum('quantity'));

        foreach ($required as $key => $requiredQuantity) {
            if ((int) ($reserved->get($key, 0)) !== (int) $requiredQuantity) {
                throw ValidationException::withMessages([
                    'preinvoice' => 'مقدار رزرو رسمی با اقلام این پیش‌فاکتور هم‌خوان نیست. تأیید مالی متوقف شد؛ ابتدا یکپارچگی رزرو بررسی شود.',
                ]);
            }
        }

        if ($reserved->keys()->diff($required->keys())->isNotEmpty()) {
            throw ValidationException::withMessages([
                'preinvoice' => 'رزرو رسمی اضافه و نامرتبط با اقلام پیش‌فاکتور وجود دارد. تأیید مالی متوقف شد؛ ابتدا یکپارچگی رزرو بررسی شود.',
            ]);
        }
    }

    public function expiredMessage(): string
    {
        return 'رزرو این پیش‌فاکتور منقضی شده است و باید توسط فروشنده مجدداً بررسی و ثبت نهایی شود.';
    }

    private function releaseStockForReservation(int $productId, int $variantId, int $quantity, ?int $source = null): void
    {
        if ($quantity <= 0) {
            return;
        }

        $variant = ProductVariant::query()
            ->whereKey($variantId)
            ->lockForUpdate()
            ->firstOrFail();

        if ((int) $variant->product_id !== $productId) {
            throw ValidationException::withMessages(['products' => 'تنوع رزرو شده با کالای پیش‌فاکتور همخوانی ندارد.']);
        }

        app(PreinvoiceBundleStockService::class)->release($productId, $variantId, $quantity, $source);
    }
}
