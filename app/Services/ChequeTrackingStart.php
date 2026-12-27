<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Separate new work from old receipts, including backdated and undated cheques. */
final class ChequeTrackingStart
{
    private static function boundary(): ?object
    {
        return once(static fn () => Schema::hasTable('cheque_tracking_start')
            ? DB::table('cheque_tracking_start')->where('id', 1)->first()
            : null);
    }

    public static function lastChequeId(): int
    {
        return (int) (self::boundary()?->last_cheque_id ?? 0);
    }

    public static function lastPaymentId(): int
    {
        return (int) (self::boundary()?->last_payment_id ?? 0);
    }

    public static function historical(?int $chequeId, int $paymentId): bool
    {
        // Receipts with a missing cheque still need to respect the boundary.
        return $chequeId !== null ? $chequeId <= self::lastChequeId() : $paymentId <= self::lastPaymentId();
    }
}
