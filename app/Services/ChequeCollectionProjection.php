<?php

namespace App\Services;

use App\Models\Cheque;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** SQL equivalent of InvoiceChequeSettlement::state for lists and totals. */
final class ChequeCollectionProjection
{
    /** Keep the original receipt date after a replacement without hiding genuine duplicate cheques. */
    public static function perReceipt(): Builder
    {
        $columns = Cheque::tracksCollection()
            ? "MIN(CASE WHEN collection_state = 'replaced' THEN id END) AS first_replaced_id,
                SUM(CASE WHEN collection_state = 'replaced' THEN 0 ELSE 1 END) AS copies"
            : 'NULL AS first_replaced_id, COUNT(*) AS copies';

        $base = DB::table('cheques')->selectRaw("invoice_payment_id, MAX(id) AS latest_id, $columns")
            ->groupBy('invoice_payment_id');
        if (!Cheque::tracksCollection() || !ChequeReceiptParts::supported()) {
            return $base->selectRaw('0 AS is_split, NULL AS split_total, 0 AS has_bounce');
        }

        $parts = DB::table('cheque_resolution_parts as rp')
            ->leftJoin('cheques as child', 'child.id', '=', 'rp.cheque_id')
            ->where(fn ($q) => $q->whereNull('child.collection_state')->orWhere('child.collection_state', '<>', 'replaced'))
            ->groupBy('rp.invoice_payment_id')
            ->selectRaw("rp.invoice_payment_id, COUNT(rp.cheque_id) AS instruments, SUM(rp.amount) AS face_total,
                MAX(CASE WHEN child.collection_state = 'bounced' OR child.status IN ('bounced','returned') THEN 1 ELSE 0 END) AS has_bounce,
                MAX(CASE WHEN rp.cheque_id IS NOT NULL AND (child.id IS NULL OR child.amount <> rp.amount
                    OR child.invoice_payment_id <> rp.invoice_payment_id) THEN 1 ELSE 0 END) AS invalid");
        return DB::query()->fromSub($base, 'ct')
            ->leftJoinSub($parts, 'cp', 'cp.invoice_payment_id', '=', 'ct.invoice_payment_id')
            ->select('ct.*')
            ->selectRaw('CASE WHEN cp.invoice_payment_id IS NULL THEN 0 ELSE 1 END AS is_split,
                CASE WHEN cp.instruments = ct.copies AND cp.invalid = 0 THEN cp.face_total ELSE 0 END AS split_total,
                COALESCE(cp.has_bounce, 0) AS has_bounce');
    }

    public static function stateSql(string $alias = 'c'): string
    {
        if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $alias)) {
            throw new InvalidArgumentException('Invalid cheque table alias.');
        }

        $tracks = Cheque::tracksCollection();
        $state = $tracks ? "$alias.collection_state" : 'NULL';
        $revision = $tracks ? "$alias.collection_revision" : '0';
        $fallback = "CASE WHEN $state = 'in_hand' THEN 'in_hand' ELSE 'unknown' END";
        // A calendar deposit establishes custody only. Closing the calendar
        // entry never establishes collection or a return by the bank.
        if (once(fn () => Schema::hasColumn('saeidian_cheque_entries', 'status'))) {
            $fallback = "COALESCE((SELECT CASE
                    WHEN sc_deposit.status = 'active' THEN 'deposited'
                    WHEN sc_deposit.status IN ('settled', 'bounced', 'cancelled') THEN 'unknown'
                END FROM saeidian_cheque_entries AS sc_deposit
                WHERE sc_deposit.cheque_id = $alias.id AND sc_deposit.kind = 'deposit' LIMIT 1), $fallback)";
        }

        return "CASE
            WHEN $alias.status IN ('bounced', 'returned') THEN 'bounced'
            WHEN $alias.status = 'cleared' THEN 'cleared'
            WHEN $state IN ('bounced', 'cleared', 'deposited', 'cash_settled', 'replaced') THEN $state
            WHEN $revision > 0 THEN CASE WHEN $state = 'in_hand' THEN 'in_hand' ELSE 'unknown' END
            ELSE $fallback END";
    }
}
