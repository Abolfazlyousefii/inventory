<?php

namespace App\Services;

use App\Models\Cheque;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Support\PhoneNormalizer;
use App\Support\SalesActivityFormat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentRegistrationService
{
    public function registerForInvoice(
        ?Invoice $invoice,
        array $payload,
        ?int $customerId = null,
        ?int $createdBy = null,
        ?string $receiptImagePath = null,
        ?string $chequeImagePath = null
    ): InvoicePayment {
        return DB::transaction(fn () => $this->record(
            $invoice, $payload, $customerId, $createdBy, $receiptImagePath
        ));
    }

    private function record(
        ?Invoice $invoice, array $payload, ?int $customerId, ?int $createdBy, ?string $receiptImagePath
    ): InvoicePayment {
        $method = (string) ($payload['method'] ?? 'cash');
        $amount = (int) ($payload['amount'] ?? 0);
        $paidAt = $method === 'cheque'
            ? ($payload['received_at'] ?? $payload['cheque_received_at'] ?? $payload['paid_at'] ?? now()->toDateString())
            : ($payload['paid_at'] ?? now()->toDateString());
        $chequeBank = filled($payload['cheque_bank_name'] ?? null)
            ? $payload['cheque_bank_name']
            : ($payload['bank_name'] ?? null);

        if (!$invoice && !$customerId) {
            throw new \LogicException('A receipt must belong to a customer or invoice.');
        }
        if ($invoice && $customerId && (int) $invoice->customer_id !== $customerId) {
            throw ValidationException::withMessages(['invoice_id' => 'مشتری دریافت با مشتری فاکتور یکسان نیست.']);
        }
        if ($method === 'cheque' && ($amount <= 0 || (int) ($payload['cheque_amount'] ?? $amount) !== $amount)) {
            throw ValidationException::withMessages(['cheque_amount' => 'مبلغ چک باید مثبت و برابر مبلغ دریافت باشد.']);
        }
        $customerId = $customerId ?: ($invoice?->customer_id ?: null);
        $reference = $payload['payment_identifier'] ?? $payload['tracking_number'] ?? null;
        // Serialize even the first receipt for a customer, including legacy finance
        // and direct service calls. Applying an existing receipt bypasses this path.
        if ($customerId && ($method === 'cheque' || ($method === 'cash' && filled($reference)))) {
            Customer::withTrashed()->whereKey($customerId)->lockForUpdate()->firstOrFail(['id']);
            if ($method === 'cheque') {
                $this->assertNewCheques($customerId, [$payload]);
            } else {
                $this->assertNewCash($customerId, $amount, $reference);
            }
        }
        $payment = InvoicePayment::query()->create([
            'invoice_id' => $invoice?->id,
            ...(!empty($payload['receipt_token']) ? ['receipt_token' => $payload['receipt_token']] : []),
            'customer_id' => $customerId,
            'created_by' => $createdBy,
            'method' => $method,
            'amount' => $amount,
            'paid_at' => $paidAt,
            'bank_name' => $method === 'cheque' ? $chequeBank : ($payload['bank_name'] ?? null),
            'payment_identifier' => $method === 'cheque'
                ? ($payload['cheque_number'] ?? $payload['payment_identifier'] ?? null)
                : $reference,
            'receipt_image' => $receiptImagePath,
            'note' => $payload['note'] ?? null,
        ]);

        if ($method === 'cheque') {
            Cheque::create([
                ...Cheque::newReceiptState(),
                'invoice_payment_id' => $payment->id,
                'bank_name' => $chequeBank,
                'branch_name' => $payload['cheque_branch_name'] ?? $payload['branch_name'] ?? null,
                'cheque_number' => $payload['cheque_number'] ?? null,
                'amount' => $amount,
                'due_date' => $payload['due_date'] ?? ($payload['cheque_due_date'] ?? null),
                'received_at' => $payload['received_at'] ?? ($payload['cheque_received_at'] ?? null),
                'customer_name' => $payload['cheque_customer_name'] ?? $payload['cheque_owner_name'] ?? null,
                'customer_code' => null,
                'account_number' => $payload['cheque_account_number'] ?? $payload['account_number'] ?? null,
                'account_holder' => $payload['cheque_account_holder'] ?? null,
                'image' => null,
                'status' => $payload['cheque_status'] ?? 'unregistered',
            ]);
        }

        $ledgerCustomerId = (int) ($payment->customer_id ?: 0);
        if ($ledgerCustomerId > 0) {
            CustomerLedger::create([
                'customer_id' => $ledgerCustomerId,
                'type' => 'credit',
                'amount' => (int) $payment->amount,
                'reference_type' => InvoicePayment::class,
                'reference_id' => $payment->id,
                'note' => $invoice
                    ? 'ثبت پرداخت برای فاکتور ' . $invoice->uuid . ' (' . $this->methodLabel($method) . ')'
                    : 'ثبت دریافت مشتری · '.$this->methodLabel($method).' · سند '.$payment->id,
            ]);
        }

        return $payment;
    }

    /** Compare Persian and Arabic spelling without changing printed bank names or leading zeroes. */
    public function comparisonKey(string $value): string
    {
        $value = strtr(PhoneNormalizer::normalizeDigits($value), ['ي' => 'ی', 'ك' => 'ک']);

        return mb_strtolower(preg_replace('/[\s\p{Cf}]+/u', '', $value) ?? '');
    }

    /** Called under the customer lock. Unreferenced cash is intentionally repeatable. */
    public function assertNewCash(
        int $customerId, int $amount, ?string $reference, ?InvoicePayment $editing = null, string $field = 'tracking_number'
    ): void {
        $key = $this->comparisonKey((string) $reference);
        if ($key === '' || ($editing?->method === 'cash' && (int) $editing->amount === $amount
            && $this->comparisonKey((string) $editing->payment_identifier) === $key)) {
            return;
        }
        $matches = InvoicePayment::query()
            ->where('customer_id', $customerId)
            ->where('method', 'cash')
            ->where('amount', $amount)
            ->whereNotNull('payment_identifier')
            ->when($editing, fn ($q) => $q->whereKeyNot($editing->id))
            ->lockForUpdate()
            ->get(['id', 'payment_identifier']);
        foreach ($matches as $prior) {
            if ($this->comparisonKey((string) $prior->payment_identifier) === $key) {
                $this->duplicate($field, 'دریافت نقدی با همین شناسه و مبلغ', $prior->id);
            }
        }
    }

    private function duplicate(string $field, string $description, int $receiptId): never
    {
        $number = SalesActivityFormat::fa($receiptId);
        throw ValidationException::withMessages([$field =>
            "$description در سند دریافت شمارهٔ $number برای این مشتری ثبت شده است. از «دریافت قبلی» استفاده کنید یا سهم فاکتورها را در گردش حساب ویرایش کنید."]);
    }

    /** A repeated bank/serial within a batch needs two explicitly different accounts. */
    public function checkBatchSerial(array &$seen, string $bank, string $number, ?string $account, string $field): void
    {
        $bank = $this->comparisonKey($bank);
        $number = $this->comparisonKey($number);
        $account = $this->comparisonKey((string) $account);
        $accounts = $seen[$bank][$number] ?? [];
        if ($accounts && ($account === '' || isset($accounts['']) || isset($accounts[$account]))) {
            throw ValidationException::withMessages([$field => 'شمارهٔ این چک در همین بانک قبلاً وارد شده است.']);
        }
        $seen[$bank][$number][$account] = true;
    }

    public function assertNewCheques(int $customerId, array $cheques, ?int $except = null): void
    {
        $candidates = [];
        foreach ($cheques as $i => $cheque) {
            $due = $cheque['due_date'] ?? $cheque['cheque_due_date'] ?? null;
            $number = $this->comparisonKey((string) ($cheque['cheque_number'] ?? ''));
            if (blank($due) || $number === '') continue;
            $candidates[$i] = [
                'amount' => (int) $cheque['amount'],
                'due_date' => InvoiceChequeSettlement::date(Carbon::parse($due)),
                'number' => $number,
                'bank' => $this->comparisonKey((string) (filled($cheque['cheque_bank_name'] ?? null)
                    ? $cheque['cheque_bank_name'] : ($cheque['bank_name'] ?? ''))),
                'account' => $this->comparisonKey((string) ($cheque['cheque_account_number'] ?? $cheque['account_number'] ?? '')),
            ];
        }
        if (!$candidates) return;
        // The customer's row is locked before this current read. A serial on its
        // own is not unique across banks, accounts or customers.
        $existing = Cheque::query()
            ->join('invoice_payments as p', 'p.id', '=', 'cheques.invoice_payment_id')
            ->where('p.customer_id', $customerId)
            ->where('p.method', 'cheque')
            ->when($except, fn ($q) => $q->where('p.id', '!=', $except))
            ->whereNotNull('cheques.due_date')
            ->whereIn('cheques.amount', array_column($candidates, 'amount'))
            ->lockForUpdate()
            ->get(['cheques.invoice_payment_id', 'cheques.due_date', 'cheques.amount', 'cheques.bank_name', 'cheques.cheque_number', 'cheques.account_number']);

        foreach ($existing as $prior) {
            foreach ($candidates as $i => $cheque) {
                if ((int) $prior->amount !== $cheque['amount'] || InvoiceChequeSettlement::date($prior->due_date) !== $cheque['due_date']
                    || $this->comparisonKey((string) $prior->bank_name) !== $cheque['bank']
                    || $this->comparisonKey((string) $prior->cheque_number) !== $cheque['number']) {
                    continue;
                }
                $priorAccount = $this->comparisonKey((string) $prior->account_number);
                $account = $cheque['account'];
                if ($priorAccount !== '' && $account !== '' && $priorAccount !== $account) {
                    continue;
                }
                $this->duplicate("cheques.$i.number", 'چکی با همین بانک، شماره، مبلغ و سررسید', $prior->invoice_payment_id);
            }
        }
    }

    public function methodLabel(string $method): string
    {
        return match ($method) {
            'cash' => 'نقدی',
            'cheque' => 'چکی',
            default => $method,
        };
    }
}
