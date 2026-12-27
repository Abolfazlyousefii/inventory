<?php

namespace App\Services;

use App\Events\InvoiceChangeAuditRequested;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CustomerLedgerService
{
    public function syncInvoiceDebit(Invoice $invoice): void
    {
        if (empty($invoice->customer_id)) {
            return;
        }

        if (in_array((string) $invoice->status, Invoice::cancelledStatuses(), true)) {
            return;
        }

        if (in_array((string) $invoice->status, [Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION], true)) {
            // The prior approved debit is authoritative until finance approves.
            return;
        }

        if ((int) $invoice->external_order_id <= 0) {
            $this->writeInvoiceDebit($invoice);
            return;
        }

        // A separate Site shipping charge remains effective until the same charge
        // is actually absorbed by an approved invoice. Never use an unapproved
        // invoice header to infer the handoff. Keep the original amount, ID and
        // note for audit; the reference type records the approved transition.
        DB::transaction(function () use ($invoice): void {
            $current = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (empty($current->customer_id) || in_array((string) $current->status, [...Invoice::cancelledStatuses(),
                Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION], true)) {
                return;
            }
            $shipping = $this->shippingHandoff($current);
            $this->writeInvoiceDebit($current);
            if ($shipping !== null) {
                $shipping->update(['reference_type' => CustomerLedger::SITE_SHIPPING_INVOICED]);
            }
        }, 3);
    }

    private function writeInvoiceDebit(Invoice $invoice): void
    {
        CustomerLedger::query()->updateOrCreate(
            [
                'customer_id' => (int) $invoice->customer_id,
                'reference_type' => Invoice::class,
                'reference_id' => (int) $invoice->id,
                'type' => 'debit',
            ],
            [
                'amount' => (int) $invoice->total,
                'note' => 'ثبت/بروزرسانی بدهکاری بابت حواله فروش ' . $invoice->uuid,
            ]
        );
    }

    private function shippingHandoff(Invoice $invoice): ?CustomerLedger
    {
        if ((int) $invoice->external_order_id <= 0) {
            return null;
        }
        $rows = CustomerLedger::query()->where('reference_id', (int) $invoice->external_order_id)
            ->whereIn('reference_type', [CustomerLedger::SITE_SHIPPING_CHARGE, CustomerLedger::SITE_SHIPPING_INVOICED])
            ->lockForUpdate()->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $row = $rows->first();
        if ($rows->count() !== 1 || (int) $row->customer_id !== (int) $invoice->customer_id
            || $row->type !== 'debit' || (int) $row->amount <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['invoice' => 'سند هزینه ارسال سایت نیاز به بررسی مالی دارد.']);
        }
        if ($row->reference_type === CustomerLedger::SITE_SHIPPING_INVOICED || (int) $invoice->shipping_price === 0) {
            // Once absorbed, the invoice remains authoritative through later
            // repricing/cancellation/restoration. Unabsorbed shipping stays separate.
            return null;
        }
        // The shipping event must have exactly one authoritative invoice and
        // one prior invoice debit. Do not repair ambiguous historical links.
        $invoiceDebits = CustomerLedger::query()->where('reference_type', Invoice::class)
            ->where('reference_id', $invoice->id)->lockForUpdate()->get();
        if (Invoice::query()->where('external_order_id', $invoice->external_order_id)->count() !== 1
            || $invoiceDebits->count() !== 1 || (int) $invoiceDebits->first()->customer_id !== (int) $invoice->customer_id
            || $invoiceDebits->first()->type !== 'debit') {
            throw \Illuminate\Validation\ValidationException::withMessages(['invoice' => 'ارتباط فاکتور و سند هزینه ارسال سایت نیاز به بررسی مالی دارد.']);
        }
        if ((int) $invoice->shipping_price !== (int) $row->amount) {
            throw \Illuminate\Validation\ValidationException::withMessages(['invoice' => 'مبلغ هزینه ارسال فاکتور با سند هزینه ارسال سایت مغایرت دارد؛ بررسی مالی لازم است.']);
        }
        return $row;
    }

    /** Includes the retained, inactive debit of a cancelled invoice. */
    public function invoiceDebits(Invoice $invoice): Builder
    {
        return CustomerLedger::query()
            ->where('reference_type', Invoice::class)
            ->where('reference_id', (int) $invoice->id)
            ->where('type', 'debit');
    }

    public function voidInvoiceDebit(Invoice $invoice, ?string $note = null): void
    {
        $rows = $this->invoiceDebits($invoice)->lockForUpdate()
            ->get(['id', 'customer_id', 'type', 'amount', 'reference_type', 'reference_id', 'note']);

        // Do not delete the approved debit. The cancelled invoice status makes it
        // ineffective; keeping it also allows a safe cancellation reversal.

        if ($rows->isEmpty()) {
            return;
        }

        $removedAmount = (int) $rows->sum('amount');
        $payload = [
            'invoice_id' => (int) $invoice->id,
            'invoice_uuid' => (string) $invoice->uuid,
            'external_order_id' => $invoice->external_order_id !== null ? (int) $invoice->external_order_id : null,
            'customer_id' => $invoice->customer_id ? (int) $invoice->customer_id : null,
            'retained_inactive_ledger_ids' => $rows->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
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
            'after' => $rows->map(fn (CustomerLedger $row) => ['id' => $row->id, 'amount' => (int) $row->amount, 'effective' => false])->values()->all(),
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
