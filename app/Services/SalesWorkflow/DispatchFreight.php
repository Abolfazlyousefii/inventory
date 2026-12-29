<?php

namespace App\Services\SalesWorkflow;

use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Support\SalesDocumentTotals;
use Illuminate\Validation\ValidationException;

final class DispatchFreight
{
    /** Called under the dispatch transaction and the ready-to-ship invoice lock. */
    public function apply(Invoice $invoice, string $type, int $cost): int
    {
        $charge = $type === 'collect' ? $cost : 0;
        $debit = $this->check($invoice, true, $charge > 0);
        if ($charge === 0) {
            return 0;
        }

        // The signed payment plan and its receipts remain at the pre-dispatch amount.
        $total = (int) $invoice->total + $charge;
        $invoice->forceFill([
            'shipping_price' => $charge,
            'total' => $total,
            'discount_breakdown' => array_replace($invoice->discount_breakdown ?? [], [
                'shipping' => $charge, 'grand_total' => $total,
            ]),
        ]);
        $debit->forceFill(['amount' => $total])->saveOrFail();

        return $charge;
    }

    public function check(Invoice $invoice, bool $lock = false, bool $charging = false): ?CustomerLedger
    {
        if (! $charging && ! $invoice->usesDispatchFreight()) {
            return null;
        }
        if ($charging) {
            $reason = match (true) {
                (bool) $invoice->external_order_id => 'برای جلوگیری از ثبت تکراری، کرایهٔ سفارش سایت باید در مالی بررسی شود.',
                ! $invoice->customer => 'برای ثبت پس‌کرایه، ابتدا حساب مشتری را در مالی مشخص کنید.',
                (int) $invoice->shipping_price !== 0, (int) $invoice->shipping_cost !== 0
                    => 'این فاکتور کرایهٔ قبلی دارد. پیش از اضافه‌کردن پس‌کرایه با مالی هماهنگ کنید.',
                default => null,
            };
            if ($reason) {
                throw ValidationException::withMessages(['shipping_cost' => $reason]);
            }
        }

        $order = $invoice->preinvoiceOrder;
        $plan = $order->sales_terms['dispatch_adjustment'] ?? $order->sales_terms['plan'] ?? [];
        $original = (int) $invoice->total;
        if ($lock) $invoice->setRelation('items', $invoice->items()->lockForUpdate()->get());
        $invalidPlan = $invoice->hasApprovedSalesTerms() && (
            (int) $invoice->customer_id !== (int) $order->customer_id
            || (int) $order->shipping_price !== 0
            || ($plan['total'] ?? null) !== $original || ($plan['increase'] ?? null) !== (int) $invoice->sales_increase
            || (isset($plan['net']) && $plan['net'] !== $original - (int) $invoice->sales_increase)
        );
        if ($invoice->shipped_at || $invoice->cancelled_at || $invoice->external_order_id
            || (int) $invoice->shipping_price !== 0 || (int) $invoice->shipping_cost !== 0
            || ! $invoice->customer_id || $invalidPlan
            || $invoice->items->isEmpty() || SalesDocumentTotals::integrityIssues($invoice)) {
            throw ValidationException::withMessages([
                'shipping_cost' => 'مشخصات فاکتور با تأیید مالی تطابق ندارد. شمارهٔ فاکتور را برای بررسی اصل سند به واحد مالی اعلام کنید.',
            ]);
        }

        // Update only the original invoice debit, never create a second receivable.
        $debits = CustomerLedger::query()->where('reference_type', Invoice::class)
            ->where('reference_id', $invoice->id)->where('type', 'debit')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();
        if ($debits->count() !== 1 || (int) $debits->first()->customer_id !== (int) $invoice->customer_id
            || (int) $debits->first()->amount !== $original) {
            throw ValidationException::withMessages([
                'shipping_cost' => 'سند بدهکاری این فاکتور نیاز به بررسی مالی دارد. کرایه و ارسال ثبت نشد.',
            ]);
        }

        return $debits->first();
    }
}
