<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Reports ERP evidence only; never infers gateway or wallet events from amounts or notes. */
class AuditCustomerLedgerIntegrity extends Command
{
    protected $signature = 'ledger:audit-integrity {--customer= : Internal customer ID} {--details : Include current balances and individual ERP records}';
    protected $description = 'Read-only customer ledger reconciliation; JSON lines, amounts in rial.';

    private int $issues = 0;

    public function handle(): int
    {
        $customer = $this->option('customer');
        if ($customer !== null && (! ctype_digit((string) $customer) || (int) $customer < 1)) {
            $this->error('Invalid customer ID.');
            return self::INVALID;
        }
        $customerId = $customer === null ? null : (int) $customer;
        $this->issues = 0;
        Invoice::query()->whereNotNull('customer_id')->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->chunkById(200, function ($invoices): void {
                $debits = CustomerLedger::where('reference_type', Invoice::class)->whereIn('reference_id', $invoices->modelKeys())->get()->groupBy('reference_id');
                foreach ($invoices as $invoice) {
                    $rows = $debits->get($invoice->id, collect());
                    $actual = (int) $rows->where('type', 'debit')->sum('amount');
                    $pending = in_array($invoice->status, [Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION], true);
                    $expected = $invoice->isCancelled() ? 0 : ($pending ? null : (int) $invoice->total);
                    $effective = $invoice->isCancelled() ? 0 : $actual;
                    $context = ['customer_id' => $invoice->customer_id, 'invoice_id' => $invoice->id, 'invoice_number' => (string) $invoice->uuid,
                        'site_order_id' => $invoice->external_order_id, 'status' => $invoice->status, 'stored_total' => (int) $invoice->total,
                        'ledger_ids' => $rows->pluck('id')->all(), 'actual_rial' => $effective, 'expected_rial' => $expected];
                    $badOwnership = $rows->contains(fn ($row) => (int) $row->customer_id !== (int) $invoice->customer_id || $row->type !== 'debit');
                    if ($badOwnership || $rows->count() > 1) {
                        $this->finding('invoice_reference_conflict', $context, 'confirmed_erp');
                    } elseif ($pending) {
                        $this->finding('pending_approval_review', $context, 'needs_approval_evidence');
                    } elseif ($expected !== $effective || (! $invoice->isCancelled() && $rows->isEmpty())) {
                        $this->finding('invoice_debit_mismatch', $context, 'confirmed_erp');
                    } elseif ($this->option('details')) {
                        $this->emit(['kind' => 'invoice'] + $context);
                    }
                    if ($invoice->external_order_id && !CustomerLedger::query()->where('reference_type', CustomerLedger::SITE_ACCOUNT_ALLOCATION)->where('reference_id', $invoice->external_order_id)->where('customer_id', $invoice->customer_id)->exists()) {
                        $this->finding('legacy_site_settlement_unverified', $context + ['source_expected_rial' => null], 'requires_site_gateway_evidence');
                    }
                }
            });
        InvoicePayment::query()->when($customerId, fn ($q) => $q->where(fn ($sub) => $sub->where('customer_id', $customerId)
            ->orWhereHas('invoice', fn ($invoice) => $invoice->where('customer_id', $customerId))))
            ->when(InvoicePayment::supportsAllocations(), fn ($query) => $query->with('allocatedInvoices:id,customer_id'))
            ->with('invoice:id,customer_id,external_order_id')->chunkById(200, function ($payments): void {
                $credits = CustomerLedger::where('reference_type', InvoicePayment::class)->whereIn('reference_id', $payments->modelKeys())->get()->groupBy('reference_id');
                $references = $payments->where('method', 'online')->pluck('payment_identifier')->filter()->unique()->values();
                $duplicates = InvoicePayment::where('method', 'online')->whereIn('payment_identifier', $references)
                    ->selectRaw('payment_identifier, COUNT(*) AS occurrences')->groupBy('payment_identifier')->havingRaw('COUNT(*) > 1')->pluck('occurrences', 'payment_identifier');
                foreach ($payments as $payment) {
                    $rows = $credits->get($payment->id, collect());
                    $context = ['customer_id' => $payment->customer_id, 'invoice_id' => $payment->invoice_id, 'payment_id' => $payment->id,
                        'site_order_id' => $payment->invoice?->external_order_id, 'method' => $payment->method, 'paid_at' => $payment->paid_at,
                        'reference_hash' => $payment->payment_identifier ? hash('sha256', (string) $payment->payment_identifier) : null,
                        'ledger_ids' => $rows->pluck('id')->all(), 'actual_rial' => (int) $rows->where('type', 'credit')->sum('amount'), 'expected_rial' => (int) $payment->amount];
                    $linked = $payment->invoice_id === null && InvoicePayment::supportsAllocations()
                        ? $payment->customer_id && in_array($payment->method, ['cash', 'cheque'], true)
                            && $payment->unappliedAmount() >= 0
                            && $payment->allocatedInvoices->every(fn ($invoice) => (int) $invoice->customer_id === (int) $payment->customer_id && (int) $invoice->pivot->amount > 0)
                        : $payment->invoice && (int) $payment->customer_id === (int) $payment->invoice->customer_id;
                    if (!$linked || $rows->count() !== 1 || $rows->contains(fn ($row) => $row->type !== 'credit' || (int) $row->customer_id !== (int) $payment->customer_id || (int) $row->amount !== (int) $payment->amount)) {
                        $this->finding('payment_ledger_conflict', $context, 'confirmed_erp');
                    } elseif ($this->option('details')) {
                        $this->emit(['kind' => 'payment'] + $context);
                    }
                    if ($payment->method === 'online' && (! $payment->payment_identifier || $duplicates->has($payment->payment_identifier))) {
                        $this->finding('online_reference_missing_or_repeated', $context, 'requires_site_gateway_evidence');
                    }
                }
            });
        CustomerLedger::query()->when($customerId, fn ($q) => $q->where('customer_id', $customerId))->chunkById(200, function ($rows): void {
            $effective = CustomerLedger::effectiveForBalance()->whereIn('id', $rows->modelKeys())->pluck('id')->flip();
            $invoiceIds = Invoice::whereIn('id', $rows->where('reference_type', Invoice::class)->pluck('reference_id'))->pluck('id')->flip();
            $paymentIds = InvoicePayment::whereIn('id', $rows->where('reference_type', InvoicePayment::class)->pluck('reference_id'))->pluck('id')->flip();
            foreach ($rows as $row) {
                $context = ['customer_id' => $row->customer_id, 'ledger_id' => $row->id, 'reference_type' => $row->reference_type,
                    'reference_id' => $row->reference_id, 'type' => $row->type, 'amount_rial' => (int) $row->amount,
                    'registered_at' => $row->created_at?->toDateTimeString(), 'effective' => $effective->has($row->id)];
                if (($row->reference_type === Invoice::class && ! $invoiceIds->has($row->reference_id))
                    || ($row->reference_type === InvoicePayment::class && ! $paymentIds->has($row->reference_id))) {
                    $this->finding('orphan_ledger_reference', $context, 'confirmed_erp');
                } elseif ($row->reference_type === null || $row->reference_id === null) {
                    $this->finding('unmapped_ledger_reference', $context, 'requires_source_evidence');
                }
                if ($this->option('details')) $this->emit(['kind' => 'ledger'] + $context);
            }
        });
        $this->auditSite($customerId);
        if ($this->option('details')) {
            Customer::withTrashed()->withBalance()->when($customerId, fn ($q) => $q->whereKey($customerId))->chunkById(200, function ($customers): void {
                foreach ($customers as $customer) $this->emit(['kind' => 'balance', 'customer_id' => $customer->id, 'opening_rial' => $customer->opening_balance,
                    'debit_rial' => (int) $customer->debit_sum, 'credit_rial' => (int) $customer->credit_sum, 'balance_rial' => $customer->balance]);
            });
        }
        $this->emit(['kind' => 'summary', 'findings' => $this->issues, 'mode' => 'read_only', 'currency' => 'IRR']);
        return self::SUCCESS;
    }

    /** Site order/transaction IDs are the evidence, not similar amounts or names. */
    private function auditSite(?int $customerId): void
    {
        $site = DB::connection('site');
        if (!$site->getSchemaBuilder()->hasTable('transactions') || !$site->getSchemaBuilder()->hasTable('orders')) {
            $this->finding('site_schema_unavailable', [], 'requires_source_evidence');
            return;
        }
        $state = $site->getSchemaBuilder()->hasColumn('transactions', 'inventory_account_state');
        Customer::withTrashed()->whereNotNull('site_customer_id')->when($customerId, fn ($q) => $q->whereKey($customerId))
            ->chunkById(100, function ($customers) use ($site, $state): void {
                foreach ($customers as $customer) {
                    $siteId = (int) $customer->site_customer_id;
                    $site->table('transactions')->where('user_id', $siteId)->where('status', 1)->chunkById(100, function ($transactions) use ($customer, $state): void {
                        foreach ($transactions as $tx) {
                            $rows = CustomerLedger::query()->where('reference_type', 'App\\Models\\Transaction')->where('reference_id', $tx->id)->get();
                            $amount = (string) $tx->amount;
                            $expected = preg_match('/^\d+$/D', $amount) && (float) $amount <= intdiv(PHP_INT_MAX, 10) ? (int) $amount * 10 : null;
                            $context = ['customer_id' => $customer->id, 'transaction_id' => $tx->id, 'site_order_id' => $tx->transactionable_type === 'App\\Models\\Order' ? $tx->transactionable_id : null,
                                'site_amount_toman' => $amount, 'expected_rial' => $expected, 'actual_rial' => (int) $rows->where('type', 'credit')->sum('amount'), 'ledger_ids' => $rows->pluck('id')->all()];
                            if ($rows->count() !== 1 || $rows->contains(fn ($r) => $r->type !== 'credit' || (int) $r->customer_id !== (int) $customer->id || (int) $r->amount !== $expected)) {
                                $this->finding('site_receipt_ledger_mismatch', $context, 'site_database_not_bank_confirmation');
                            }
                            if ($state && $tx->inventory_account_state === 'verified') $this->finding('verified_receipt_pending_post', $context, 'site_database');
                        }
                    });
                    $site->table('orders')->where('user_id', $siteId)->where('status', 'paid')->chunkById(100, function ($orders) use ($customer): void {
                        foreach ($orders as $order) {
                            $invoice = Invoice::query()->where('external_order_id', $order->id)->first();
                            $legacy = CustomerLedger::query()->where('reference_type', 'App\\Models\\Order')->where('reference_id', $order->id)->get();
                            $context = ['customer_id' => $customer->id, 'site_order_id' => $order->id, 'invoice_id' => $invoice?->id, 'invoice_status' => $invoice?->status, 'legacy_ledger_ids' => $legacy->pluck('id')->all(), 'legacy_debit_rial' => (int) $legacy->where('type','debit')->sum('amount')];
                            if ($legacy->isNotEmpty() && $invoice) $this->finding('legacy_order_debit_overlaps_invoice_or_cancellation', $context, 'confirmed_erp_needs_finance_review');
                            if ($invoice && (int) $invoice->customer_id !== (int) $customer->id) $this->finding('site_order_customer_mismatch', $context, 'confirmed_mapping');
                            if ($invoice && InvoicePayment::where('invoice_id', $invoice->id)->where('method','online')->exists()) $this->finding('site_invoice_online_receipt_needs_reconciliation', $context, 'requires_bank_evidence');
                            if (!$invoice && !CustomerLedger::query()->where('reference_type', CustomerLedger::SITE_ACCOUNT_ALLOCATION)->where('reference_id', $order->id)->exists()) $this->finding('paid_site_order_missing_allocation_and_invoice', $context, 'requires_source_evidence');
                        }
                    });
                }
            });
    }

    private function finding(string $kind, array $data, string $confidence): void
    {
        $this->issues++;
        // Amount mismatch is not a proposed correction until source evidence is reviewed.
        $this->emit(['kind' => $kind, 'confidence' => $confidence, 'review' => 'pending_finance', 'proposed_balance_delta' => null] + $data);
    }

    private function emit(array $data): void
    {
        $this->line(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
