<?php

namespace App\Services\SalesWorkflow;

use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Support\SalesDocumentTotals;
use Illuminate\Validation\ValidationException;

final class DispatchFreight
{
    public function check(Invoice $invoice, bool $lock = false): void
    {
        if (! $invoice->usesDispatchFreight()) {
            return;
        }

        $order = $invoice->preinvoiceOrder;
        $plan = $order->sales_terms['dispatch_adjustment'] ?? $order->sales_terms['plan'] ?? [];
        $original = (int) $invoice->total;
        if ($lock) $invoice->setRelation('items', $invoice->items()->lockForUpdate()->get());
        if ($invoice->shipped_at || $invoice->cancelled_at || $invoice->external_order_id
            || (int) $invoice->shipping_price !== 0 || (int) $invoice->shipping_cost !== 0
            || ! $invoice->customer_id || (int) $invoice->customer_id !== (int) $order->customer_id
            || ($plan['total'] ?? null) !== $original || ($plan['increase'] ?? null) !== (int) $invoice->sales_increase
            || (isset($plan['net']) && $plan['net'] !== $original - (int) $invoice->sales_increase)
            || $invoice->items->isEmpty() || SalesDocumentTotals::integrityIssues($invoice)) {
            throw ValidationException::withMessages([
                'shipping_cost' => 'مشخصات فاکتور با تأیید مالی تطابق ندارد. شمارهٔ فاکتور را برای بررسی اصل سند به واحد مالی اعلام کنید.',
            ]);
        }

        // Dispatch must verify the original debit without changing its amount or ownership.
        $debits = CustomerLedger::query()->where('reference_type', Invoice::class)
            ->where('reference_id', $invoice->id)->where('type', 'debit')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();
        if ($debits->count() !== 1 || (int) $debits->first()->customer_id !== (int) $invoice->customer_id
            || (int) $debits->first()->amount !== $original) {
            throw ValidationException::withMessages([
                'shipping_cost' => 'سند بدهکاری این فاکتور نیاز به بررسی مالی دارد. کرایه و ارسال ثبت نشد.',
            ]);
        }
    }
}
