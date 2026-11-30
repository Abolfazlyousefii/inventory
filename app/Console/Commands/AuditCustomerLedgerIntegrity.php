<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Illuminate\Console\Command;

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
                    $pending = $invoice->awaitsFinancialReapproval();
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
                    if ($invoice->external_order_id && $invoice->site_credit_applied === null) {
                        $this->finding('legacy_site_settlement_unverified', $context + ['source_expected_rial' => null], 'requires_site_gateway_evidence');
                    }
                }
            });
        InvoicePayment::query()->when($customerId, fn ($q) => $q->where(fn ($sub) => $sub->where('customer_id', $customerId)
            ->orWhereHas('invoice', fn ($invoice) => $invoice->where('customer_id', $customerId))))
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
                    if (! $payment->invoice || (int) $payment->customer_id !== (int) $payment->invoice->customer_id
                        || $rows->count() !== 1 || $rows->contains(fn ($row) => $row->type !== 'credit' || (int) $row->customer_id !== (int) $payment->customer_id || (int) $row->amount !== (int) $payment->amount)) {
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
        if ($this->option('details')) {
            Customer::withTrashed()->withBalance()->when($customerId, fn ($q) => $q->whereKey($customerId))->chunkById(200, function ($customers): void {
                foreach ($customers as $customer) $this->emit(['kind' => 'balance', 'customer_id' => $customer->id, 'opening_rial' => $customer->opening_balance,
                    'debit_rial' => (int) $customer->debit_sum, 'credit_rial' => (int) $customer->credit_sum, 'balance_rial' => $customer->balance]);
            });
        }
        $this->emit(['kind' => 'summary', 'findings' => $this->issues, 'mode' => 'read_only', 'currency' => 'IRR']);
        return self::SUCCESS;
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
