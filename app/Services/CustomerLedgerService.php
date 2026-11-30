<?php

namespace App\Services;

use App\Events\InvoiceChangeAuditRequested;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerLedgerService
{
    public function syncInvoiceDebit(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice): void {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if (! $invoice->customer_id || $invoice->isCancelled()
                || $invoice->awaitsFinancialReapproval()) {
                return;
            }

            $rows = $this->invoiceDebits($invoice)->lockForUpdate()->get();
            if ($rows->count() > 1 || ($rows->isNotEmpty() && (int) $rows->first()->customer_id !== (int) $invoice->customer_id)) {
                throw ValidationException::withMessages(['invoice' => 'سند بدهکاری فاکتور تکراری یا متعلق به مشتری دیگری است؛ بررسی مالی لازم است.']);
            }
            $row = $rows->first();
            if ($row && (int) $row->amount === (int) $invoice->total) {
                return;
            }
            $attributes = ['amount' => (int) $invoice->total, 'note' => 'ثبت/بروزرسانی بدهکاری بابت حواله فروش '.$invoice->uuid];
            if ($row) {
                $row->update($attributes);
            } else {
                CustomerLedger::create($attributes + [
                    'customer_id' => (int) $invoice->customer_id,
                    'reference_type' => Invoice::class,
                    'reference_id' => (int) $invoice->id,
                    'type' => 'debit',
                ]);
            }
        });
    }

    public function invoiceDebits(Invoice $invoice): \Illuminate\Database\Eloquent\Builder
    {
        return CustomerLedger::query()->where('reference_type', Invoice::class)
            ->where('reference_id', $invoice->id)->where('type', 'debit');
    }

    public function voidInvoiceDebit(Invoice $invoice, ?string $note = null): void
    {
        // The cancelled invoice status makes these rows ineffective. Keep the
        // approved debit and its original registration date for audit and undo.
        $rows = $this->invoiceDebits($invoice)->lockForUpdate()->get();

        if ($rows->isEmpty()) {
            return;
        }

        $removedAmount = (int) $rows->sum('amount');
        $payload = [
            'invoice_id' => (int) $invoice->id,
            'invoice_uuid' => (string) $invoice->uuid,
            'external_order_id' => $invoice->external_order_id !== null ? (int) $invoice->external_order_id : null,
            'customer_id' => $invoice->customer_id ? (int) $invoice->customer_id : null,
            'removed_ledger_ids' => [],
            'retained_ledger_ids' => $rows->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'notes_target' => 'customer_ledgers.note / invoice cancellation audit',
            'notes_candidate' => [
                'schema_version' => 1,
                'financial_ledger' => [
                    'operation' => 'invoice_debit_voided',
                    'removed_debit_amount' => $removedAmount,
                    'customer_became_more_creditor_by' => $removedAmount,
                    'reason' => $note,
                    'invoice_id' => (int) $invoice->id,
                    'invoice_uuid' => (string) $invoice->uuid,
                ],
            ],
            'before' => $rows->map(fn (CustomerLedger $row) => [
                'id' => (int) $row->id,
                'customer_id' => (int) $row->customer_id,
                'type' => (string) $row->type,
                'amount' => (int) $row->amount,
                'reference_type' => $row->reference_type,
                'reference_id' => $row->reference_id !== null ? (int) $row->reference_id : null,
                'note' => $row->note,
            ])->values()->all(),
            'after' => ['effective' => false, 'retained' => true],
            'customer_balance_effect' => [
                'debt_delta' => -$removedAmount,
                'debit_effect_amount' => 0,
                'credit_effect_amount' => $removedAmount,
                'meaning' => 'بدهی فاکتور از گردش مشتری حذف شد؛ در صورت باقی‌ماندن پرداخت‌ها، مشتری به همین میزان بستانکارتر می‌شود.',
            ],
        ];

        $dispatch = static fn () => InvoiceChangeAuditRequested::dispatch('customer_invoice_debit_voided', $payload);
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($dispatch);
            return;
        }

        $dispatch();
    }
}
