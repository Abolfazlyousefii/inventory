<?php

namespace App\Services;

use App\Models\{Cheque, InvoicePayment};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};

/**
 * Partition an existing receipt into integer rial intervals. The receipt and
 * its invoice allocations are authoritative. Replacing a child subdivides
 * just its own interval, so none of the other children move.
 */
final class ChequeReceiptParts
{
    public static function supported(): bool
    {
        return once(fn () => Schema::hasTable('cheque_resolution_parts'));
    }

    public static function intervalShares(array $shares, int $offset, int $amount): array
    {
        ksort($shares, SORT_NUMERIC);
        $cursor = 0;
        $result = [];
        foreach ($shares as $id => $share) {
            $end = $cursor + (int) $share;
            $overlap = min($offset + $amount, $end) - max($offset, $cursor);
            if ($overlap > 0) $result[$id] = $overlap;
            $cursor = $end;
        }
        return $result;
    }

    public static function active(array $paymentIds, bool $lock = false): Collection
    {
        if (!$paymentIds || !self::supported()) return collect();
        return DB::table('cheque_resolution_parts as cp')
            ->join('cheque_resolutions as r', 'r.id', '=', 'cp.resolution_id')
            ->leftJoin('cheques as part', 'part.id', '=', 'cp.cheque_id')
            ->whereIntegerInRaw('cp.invoice_payment_id', $paymentIds)
            ->where(fn ($q) => $q->whereNull('part.collection_state')->orWhere('part.collection_state', '<>', 'replaced'))
            ->orderBy('cp.offset_rial')->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['cp.*', 'r.effective_date','r.cash_reference','r.cheque_id as parent_id'])
            ->groupBy('invoice_payment_id');
    }

    /** Multiple records are legitimate only when the entire split reconciles exactly. */
    public static function valid(InvoicePayment $payment, Collection $cheques, Collection $parts): bool
    {
        if ($payment->method !== 'cheque' || (int) $payment->amount < 1 || $cheques->isEmpty()) return false;
        if ($parts->isEmpty()) {
            return $cheques->count() === 1 && (int) $payment->id === (int) $cheques->first()->invoice_payment_id
                && (int) $payment->amount === $cheques->first()->amount;
        }
        $remaining = $cheques->keyBy('id');
        $cursor = 0;
        foreach ($parts as $part) {
            if ((int) $part->offset_rial !== $cursor || (int) $part->amount < 1
                || (int) $part->invoice_payment_id !== (int) $payment->id) return false;
            if ($part->cheque_id) {
                $c = $remaining->pull($part->cheque_id);
                if (!$c || $c->amount !== (int) $part->amount || (int) $c->invoice_payment_id !== (int) $payment->id) return false;
            } elseif (blank($part->cash_reference)) {
                return false;
            }
            $cursor += (int) $part->amount;
        }
        return $remaining->isEmpty() && $cursor === (int) $payment->amount;
    }

    public static function matches(InvoicePayment $payment, Cheque $cheque): bool
    {
        if ((int) $cheque->invoice_payment_id !== (int) $payment->id) return false;
        $cheques = $payment->relationLoaded('currentInstruments') ? $payment->currentInstruments : $payment->currentInstruments()->get();
        $parts = self::active([$payment->id])->get($payment->id, collect());
        return $cheques->contains('id', $cheque->id) && self::valid($payment, $cheques, $parts);
    }

    public static function offset(Cheque $cheque): int
    {
        if (!self::supported()) return 0;
        return (int) DB::table('cheque_resolution_parts')->where('cheque_id', $cheque->id)->value('offset_rial');
    }
}
