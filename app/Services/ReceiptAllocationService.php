<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Services\SalesWorkflow\SaleDiscrepancy;
use App\Support\ActivityLogger;
use App\Support\JalaliDate;
use App\Support\SalesWorkflow;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReceiptAllocationService
{
    /** Separate opt-in targets. Never count an unapproved increase in debt or FIFO allocation. */
    public function reviewTargets(User $actor, Collection $invoices, Collection $payments): array
    {
        $pending = $invoices->where('status', Invoice::STATUS_PENDING_FINANCE_REAPPROVAL)->keyBy('id');
        if ($pending->isEmpty() || !SalesWorkflow::canReview($actor, 'finance')) return [];

        $targets = [];
        foreach (Invoice::with(['preinvoiceOrder', 'items'])->whereKey($pending->keys()->all())->get() as $invoice) {
            $invoice->setRelation('approvedDebitRows', $pending[$invoice->id]->approvedDebitRows);
            $covered = (int) $payments->get($invoice->id, collect())->sum('amount') + $pending[$invoice->id]->account_allocation;
            if ($target = $this->reviewTarget($invoice, $covered)) $targets[$invoice->id] = $target;
        }
        return $targets;
    }

    private function reviewTarget(Invoice $invoice, int $covered): ?array
    {
        if ($invoice->status !== Invoice::STATUS_PENDING_FINANCE_REAPPROVAL || $invoice->cancelled_at
            || !$invoice->canProposeCollectionChange()
            || (int) $invoice->preinvoiceOrder->customer_id !== (int) $invoice->customer_id
            || $invoice->approved_ledger_amount !== (int) $invoice->total) return null;

        $terms = $invoice->preinvoiceOrder->sales_terms;
        $base = $terms['dispatch_adjustment'] ?? $terms['plan'] ?? [];
        $request = $terms['review_request'] ?? [];
        if (empty($request['id']) || ($request['version'] ?? null) !== SaleDiscrepancy::version($invoice)
            || ($request['old_total'] ?? null) !== (int) $invoice->total || ($base['total'] ?? null) !== (int) $invoice->total
            || ($request['open_amount'] ?? null) !== ($base['open_amount'] ?? 0)
            || !is_int($request['total'] ?? null) || ($request['discount'] ?? PHP_INT_MAX) >= (int) $invoice->invoice_discount_amount) {
            return null;
        }
        $remaining = min($request['total'] - $invoice->total, $request['total'] - $request['open_amount'] - $covered);
        if ($remaining < 1) return null;
        $version = hash('sha256', json_encode([$request, $covered], JSON_THROW_ON_ERROR));
        return ['key'=>'review:'.$invoice->id.':'.$version, 'remaining'=>$remaining];
    }

    /** The caller already holds both the customer and invoice locks. */
    public function assertReviewTarget(User $actor, Invoice $invoice, string $key, int $amount): int
    {
        abort_unless(SalesWorkflow::canReview($actor, 'finance'), 403);
        $invoice->setRelation('preinvoiceOrder', $invoice->preinvoiceOrder()->lockForUpdate()->first());
        $invoice->setRelation('items', $invoice->items()->lockForUpdate()->get());
        $target = $this->reviewTarget($invoice, $invoice->allocatedPaymentTotal());
        if (!$target || !hash_equals($target['key'], $key) || $amount > $target['remaining']) {
            throw ValidationException::withMessages([
                'invoice_id'=>'درخواست اصلاح تغییر کرده یا مبلغ از مابه‌التفاوت بیشتر است. گردش حساب را دوباره بررسی کنید.',
            ]);
        }
        return $target['remaining'];
    }

    /** Lock invoices in key order, independently of the visible oldest-first order. */
    public function options(Customer $customer, array $original = [], bool $lock = false): Collection
    {
        $invoices = Invoice::query()->where('customer_id', $customer->id)
            ->whereNotIn('status', Invoice::cancelledStatuses())->whereNull('cancelled_at')
            ->orderBy('id');
        $ids = $lock ? (clone $invoices)->lockForUpdate()->pluck('id')->all() : null;
        if ($ids === []) return collect();

        // Read after acquiring the invoice locks. Include ordinary receipts,
        // other shares, and existing site-account applications exactly once.
        return $invoices->when($ids !== null, fn ($q) => $q->whereIntegerInRaw('invoices.id', $ids))
            ->select(['id', 'uuid', 'customer_id', 'status', 'document_date', 'created_at', 'total'])
            ->withAppliedReturns($ids)
            ->selectRaw(Invoice::allocatedPaymentSql().' AS covered')
            ->get()->map(fn (Invoice $invoice) => $this->option(
                $invoice, (int) $invoice->covered - ($original[$invoice->id] ?? 0)
            ))->keyBy('id');
    }

    public function option(Invoice $invoice, int $covered): array
    {
        $date = $invoice->display_document_date;
        return [
            'id' => (int) $invoice->id,
            'uuid' => $invoice->uuid,
            'date' => $date?->format('Y-m-d') ?? '9999-12-31',
            'date_label' => $date ? JalaliDate::date($date) : '—',
            'remaining' => max((int) $invoice->net_receivable - $covered, 0),
        ];
    }

    /** Recompute the preview under lock. A stale browser must not redirect money. */
    public function validateShares(Customer $customer, int $amount, array $input, array $original = []): array
    {
        $options = $this->options($customer, $original, true);
        $shares = [];
        $unapplied = $amount;
        foreach ($input['allocations'] ?? [] as $id => $part) {
            if (!is_int($id) || $id < 1 || !isset($options[$id])) {
                $this->fail('یکی از فاکتورها لغو شده یا متعلق به این مشتری نیست.');
            }
            $part = (int) $part;
            if ($part < 1 || $part > $options[$id]['remaining']) {
                $this->fail('سهم فاکتور '.$options[$id]['uuid'].' از ماندهٔ فعلی آن بیشتر است. مانده‌ها را دوباره بررسی کنید.');
            }
            if ($part > $unapplied) {
                $this->fail('جمع سهم فاکتورها از مبلغ دریافت بیشتر است.');
            }
            $shares[$id] = $part;
            $unapplied -= $part;
        }
        ksort($shares);
        if ($input['allocation_mode'] === 'oldest') {
            $rest = $amount;
            $expected = [];
            foreach ($options->sortBy([['date', 'asc'], ['id', 'asc']]) as $row) {
                if (!$rest) break;
                if (!$row['remaining']) continue;
                $expected[$row['id']] = min($rest, $row['remaining']);
                $rest -= $expected[$row['id']];
            }
            ksort($expected);
            if ($shares !== $expected) {
                $this->fail('مانده یا ترتیب فاکتورها تغییر کرده است. تقسیم خودکار را دوباره بررسی کنید.');
            }
        }
        if ($unapplied && empty($input['confirm_credit'])) {
            $this->fail('برای نگهداری مبلغ باقی‌مانده در حساب مشتری، ثبت اعتبار تخصیص‌نیافته را تأیید کنید.');
        }

        return $shares;
    }

    /** Changing assignments never creates a second payment, cheque or ledger entry. */
    public function replace(InvoicePayment $payment, array $shares): void
    {
        if ($payment->invoice_id !== null || !$payment->customer_id || array_sum($shares) > (int) $payment->amount) {
            $this->fail('مبلغ یا نوع دریافت با تقسیم فاکتورها هماهنگ نیست.');
        }

        $payment->allocatedInvoices()->sync(collect($shares)->map(fn ($amount) => ['amount' => $amount])->all());
        $payment->unsetRelation('allocatedInvoices');
    }

    /** Cancellation leaves the receipt intact. Only this invoice's share becomes available. */
    public function releaseOnCancellation(Invoice $invoice, ?int $actorId): array
    {
        if (!InvoicePayment::supportsAllocations()) return [];
        $released = [];
        $payments = $invoice->sharedPayments()->orderBy('invoice_payments.id')->lockForUpdate()->get();
        foreach ($payments as $payment) {
            $released[$payment->id] = [
                'amount' => (int) $payment->pivot->amount,
                'total' => (int) $payment->amount,
                'method' => $payment->method,
            ];
            $payment->allocatedInvoices()->detach($invoice->id);
            ActivityLogger::logForActor($actorId, 'receipt_allocation_released', $payment,
                'سهم فاکتور لغوشده به اعتبار تخصیص‌نیافته مشتری برگشت.', [
                    'invoice_id' => $invoice->id, 'customer_id' => $payment->customer_id,
                    'amount' => (int) $payment->pivot->amount,
                ]);
        }
        return $released;
    }

    /** Restore only this cancellation's shares. Never take money from a later allocation. */
    public function restoreAfterCancellation(Invoice $invoice, ?array $released, ?int $actorId): void
    {
        // Old receipts did not record released shares. A later unassigned
        // payment cannot tell us whether it originally covered this invoice.
        if ($released === null && $invoice->customer_id && InvoicePayment::supportsAllocations()
            && InvoicePayment::query()->where('customer_id', $invoice->customer_id)->whereNull('invoice_id')->lockForUpdate()->exists()) {
            $this->fail('سهم فاکتور از دریافت‌های قبلی ثبت نشده است. ابتدا ارجاع‌های مشتری را در امور مالی بررسی کنید.');
        }
        if (!$released) return;
        if (!InvoicePayment::supportsAllocations()) {
            $this->fail('امکان بررسی ارجاع‌های قبلی دریافت وجود ندارد. ابتدا وضعیت مالی فاکتور را بررسی کنید.');
        }

        ksort($released, SORT_NUMERIC);
        foreach ($released as $paymentId => $share) {
            $payment = InvoicePayment::query()->lockForUpdate()->find($paymentId);
            $amount = (int) ($share['amount'] ?? 0);
            if (!$payment || $payment->invoice_id !== null || !$invoice->customer_id
                || (int) $payment->customer_id !== (int) $invoice->customer_id
                || (int) $payment->amount !== ($share['total'] ?? null)
                || $payment->method !== ($share['method'] ?? null) || $amount <= 0) {
                $this->fail('مشخصات دریافت قبلی تغییر کرده است. پیش از لغو کنسلی، ارجاع‌های مالی فاکتور را بررسی کنید.');
            }

            $assigned = DB::table('invoice_payment_allocations')->where('invoice_payment_id', $paymentId)
                ->lockForUpdate()->pluck('amount', 'invoice_id');
            if ($assigned->has($invoice->id) || (int) $payment->amount - $assigned->sum() < $amount) {
                $this->fail('سهم قبلی فاکتور دوباره تخصیص یافته است. ابتدا ارجاع‌های دریافت را در امور مالی بررسی کنید.');
            }
            $payment->allocatedInvoices()->attach($invoice->id, ['amount' => $amount]);
            ActivityLogger::logForActor($actorId, 'receipt_allocation_restored', $payment,
                'با لغو کنسلی، سهم قبلی دریافت به فاکتور برگشت.', [
                    'invoice_id' => $invoice->id, 'customer_id' => $payment->customer_id, 'amount' => $amount,
                ]);
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['allocations' => $message]);
    }
}
