<?php

namespace App\Services;

use App\Models\PreinvoiceOrder;
use App\Models\User;
use App\Support\ReservationSideEffects;
use App\Support\SalesWorkflow;

class PreinvoiceReservationExpiryService
{
    public function __construct(private readonly PreinvoiceReservationService $reservations) {}

    /** XAMPP may be closed at the scheduled release time. Catch up only this workflow. */
    public function releaseOverdueSalesOrders(?int $onlyId = null): void
    {
        if (! SalesWorkflow::enabled()) {
            return;
        }
        $due = PreinvoiceOrder::query()
            ->when($onlyId !== null, fn ($query) => $query->whereKey($onlyId))
            ->whereIn('sales_stage', ['manager', 'credit', 'finance', 'returned'])
            ->where('status', PreinvoiceOrder::STATUS_PENDING_FINANCE)
            ->whereNull('stock_released_at')
            ->where('stock_frozen_until', '<=', now())
            ->whereDoesntHave('invoice');
        foreach ((clone $due)->orderBy('stock_frozen_until')->limit(30)->pluck('id') as $id) {
            ReservationSideEffects::transaction(function () use ($due, $id) {
                $order = (clone $due)->whereKey($id)->lockForUpdate()->first();
                if ($order) {
                    $this->expireIfNeeded($order, null, 'sales_queue');
                }
            });
        }
    }

    public function expireIfNeeded(PreinvoiceOrder $order, ?User $actor = null, string $source = 'scheduler'): array
    {
        if ($order->status === PreinvoiceOrder::STATUS_RESERVATION_EXPIRED) {
            return ['expired' => false, 'already_expired' => true, 'released_reservations' => 0, 'released_quantity' => 0];
        }

        if ($order->stock_frozen_until === null || $order->stock_frozen_until->isFuture()) {
            return ['expired' => false, 'released_reservations' => 0, 'released_quantity' => 0];
        }

        return $this->reservations->expirePreinvoiceReservations($order, $actor, 'reservation_expired_'.$source);
    }
}
