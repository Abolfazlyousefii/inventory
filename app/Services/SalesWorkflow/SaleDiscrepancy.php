<?php

namespace App\Services\SalesWorkflow;

use App\Models\{CustomerLedger, Invoice, User};
use App\Services\{CustomerLedgerService, InventoryCountFreezeService, SalesHavalehHistoryService, WarehouseCollectionService};
use App\Support\{PageAccessCatalog, SalesDocumentTotals, SalesWorkflow};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The warehouse proposes a change. Only finance may apply it to a posted sale. */
final class SaleDiscrepancy
{
    public const KINDS = [
        'physical_shortage' => 'کسری موجودی',
        'quantity_decreased' => 'کاهش تعداد یا حذف کالا',
        'discount' => 'اصلاح تخفیف کل',
        'payment' => 'مغایرت دریافت‌ها',
    ];

    public function __construct(
        private readonly DispatchReview $receipts,
        private readonly WarehouseCollectionService $warehouse,
        private readonly CustomerLedgerService $ledger,
        private readonly SalesHavalehHistoryService $history,
    ) {}

    public static function canDiscount(User $actor): bool
    {
        return $actor->isAdministrator() || $actor->hasPermission('warehouse.collection.adjust_price')
            || (SalesWorkflow::localAssignment($actor, config('sales_workflow.local_discount_user_id'))
                && PageAccessCatalog::userCan($actor, 'page.warehouse.collection'));
    }

    private function fail(string $text): never
    {
        throw ValidationException::withMessages(['review' => $text]);
    }

    public static function version(Invoice $invoice): string
    {
        return hash('sha256', json_encode([
            $invoice->only(['id','customer_id','total','sales_increase','invoice_discount_amount','preinvoice_order_id','shipping_price','shipping_cost']),
            $invoice->items->map->only(['id','product_id','variant_id','source_warehouse_id','price','quantity','line_total']),
            $invoice->preinvoiceOrder?->sales_terms['dispatch_adjustment'] ?? null,
            count($invoice->preinvoiceOrder?->sales_history ?? []),
            // Keep the version of outstanding pre-credit proposals unchanged.
            ...isset($invoice->preinvoiceOrder?->sales_terms['customer_credit'])
                ? [$invoice->preinvoiceOrder->sales_terms['customer_credit']] : [],
        ], JSON_THROW_ON_ERROR));
    }

    private function lock(Invoice $invoice, string $status): Invoice
    {
        $current = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
        $current->setRelation('preinvoiceOrder', $current->preinvoiceOrder()->lockForUpdate()->first());
        abort_unless(SalesWorkflow::enabled() && $current->hasApprovedSalesTerms(), 409);
        if ($current->status !== $status || $current->shipped_at || $current->cancelled_at || $current->external_order_id) {
            $this->fail('وضعیت فاکتور عوض شده است. صف را دوباره باز کنید.');
        }
        $current->assertStockDeducted();
        $current->setRelation('items', $current->items()->with(['product','variant'])->lockForUpdate()->get());
        $this->assertApprovedDocument($current);
        return $current;
    }

    public function assertApprovedDocument(Invoice $current): void
    {
        $terms = $current->preinvoiceOrder->sales_terms;
        $plan = $terms['dispatch_adjustment'] ?? $terms['plan'] ?? [];
        if (!$current->customer_id || (int) $current->customer_id !== (int) $current->preinvoiceOrder->customer_id
            || $current->items->isEmpty() || (int) $current->shipping_cost
            || ($current->usesDispatchFreight() && (int) $current->shipping_price !== 0)
            || (int) $current->shipping_price !== (int) $current->preinvoiceOrder->shipping_price
            || ($plan['total'] ?? null) !== (int) $current->total || ($plan['increase'] ?? null) !== (int) $current->sales_increase
            || SalesDocumentTotals::integrityIssues($current)) {
            $this->fail('مبلغ فاکتور با آخرین تأیید مالی تطابق ندارد. ابتدا سند را بررسی کنید.');
        }
    }

    public function report(Invoice $invoice, User $actor, string $kind, string $reason,
        array $quantities = [], ?int $discount = null, ?string $version = null): Invoice
    {
        $payment = $kind === 'payment';
        abort_unless(PageAccessCatalog::userCanRoute($actor, $payment ? 'warehouse.shipping.review' : 'vouchers.sales.queue.report'), 403);
        if (!isset(self::KINDS[$kind]) || mb_strlen(trim($reason)) < 3 || mb_strlen($reason) > 1000) {
            $this->fail('نوع مغایرت و توضیح آن را وارد کنید.');
        }
        return DB::transaction(function () use ($invoice, $actor, $kind, $reason, $quantities, $discount, $version, $payment) {
            $current = $this->lock($invoice, $payment ? Invoice::STATUS_READY_TO_SHIP : Invoice::STATUS_COLLECTING);
            $order = $current->preinvoiceOrder;
            $terms = $order->sales_terms;
            if (isset($terms['review_request']) || (!$payment && !hash_equals(self::version($current), (string) $version))) {
                $this->fail('اطلاعات فاکتور تغییر کرده است. صفحه را تازه کنید.');
            }
            if (!$payment) abort_unless($current->canProposeCollectionChange(), 409);
            $oldDiscount = (int) $current->invoice_discount_amount;
            $discount ??= $oldDiscount;
            if ($payment && ($discount !== $oldDiscount || $quantities)) $this->fail('ارجاع ارسال فقط برای بررسی دریافت‌هاست.');
            if ($discount !== $oldDiscount) abort_unless(self::canDiscount($actor), 403);
            $initial = $current->items->mapWithKeys(fn ($row) => [$row->id => (int) $row->quantity])->all();
            if ($payment) $quantities = $initial;
            if (array_diff_key($quantities, $initial) || array_diff_key($initial, $quantities)) {
                $this->fail('فهرست اقلام کامل نیست. صفحه را دوباره باز کنید.');
            }
            $subtotal = 0;
            $changed = [];
            foreach ($current->items as $item) {
                $qty = $quantities[$item->id];
                if (!is_int($qty) || $qty < 0 || $qty > $initial[$item->id] || $item->line_discount_amount || $item->price < 1) {
                    $this->fail('فقط کاهش تعداد یا حذف یک ردیف مجاز است.');
                }
                $subtotal += $qty * $item->price;
                if ($qty !== $initial[$item->id]) {
                    $changed[] = ($item->variant_name_snapshot ?: $item->variant?->variant_name ?: 'ردیف '.$item->id)
                        .' از '.$initial[$item->id].' به '.$qty;
                }
            }
            if ($discount < 0 || $discount >= $subtotal) $this->fail('حداقل یک کالا بماند و تخفیف کمتر از جمع کالاها باشد.');
            if (!$payment && (($kind === 'discount' && ($changed || $discount === $oldDiscount))
                || ($kind !== 'discount' && !$changed))) $this->fail('نوع مغایرت را متناسب با تغییر تعداد یا تخفیف انتخاب کنید.');
            $total = $payment ? (int) $current->total : $subtotal - $discount + (int) $current->sales_increase;
            $base = $terms['dispatch_adjustment'] ?? $terms['plan'];
            // A reduction first consumes the previously approved open balance. Never grant more credit.
            $open = max(0, ($base['open_amount'] ?? 0) - max(0, $base['total'] - $total));
            $proposal = [
                'id'=>(string) Str::uuid(), 'kind'=>$kind, 'reason'=>trim($reason), 'actor'=>$actor->name,
                'actor_id'=>$actor->id, 'quantities'=>$quantities, 'old_discount'=>$oldDiscount, 'discount'=>$discount,
                'old_total'=>(int) $current->total, 'total'=>$total, 'open_amount'=>$open, 'subtotal'=>$subtotal,
                'changes'=>implode('، ', $changed),
            ];
            $detail = self::KINDS[$kind].'، مبلغ از '.number_format($current->total).' به '.number_format($total).' ریال';
            if ($discount !== $oldDiscount) $detail .= '، تخفیف از '.number_format($oldDiscount).' به '.number_format($discount).' ریال';
            SalesWorkflow::record($order, $actor, 'ارجاع مغایرت به مالی', $reason, $detail.' '.$proposal['changes']);
            $proposal['version'] = self::version($current);
            $terms['review_request'] = $proposal;
            $order->forceFill(['sales_terms'=>$terms])->save();
            $this->transition($current, $actor, Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, 'sale_referred', $reason);
            return $current;
        }, 3);
    }

    public function decide(Invoice $invoice, User $actor, string $id, bool $approve, string $reason, ?string $seen = null): Invoice
    {
        abort_unless(SalesWorkflow::canReview($actor, 'finance'), 403);
        if (mb_strlen(trim($reason)) < 3 || mb_strlen($reason) > 1000) $this->fail('توضیح تصمیم مالی را ثبت کنید.');
        return DB::transaction(function () use ($invoice, $actor, $id, $approve, $reason, $seen) {
            $current = $this->lock($invoice, Invoice::STATUS_PENDING_FINANCE_REAPPROVAL);
            $order = $current->preinvoiceOrder;
            $terms = $order->sales_terms;
            $request = $terms['review_request'] ?? [];
            if (($request['id'] ?? null) !== $id || ($request['version'] ?? null) !== self::version($current)) {
                $this->fail('این درخواست تغییر کرده یا قبلاً بررسی شده است. فهرست را تازه کنید.');
            }
            $paymentOnly = $request['kind'] === 'payment';
            if (!$paymentOnly) abort_unless($current->canProposeCollectionChange(), 409);
            $next = $paymentOnly ? Invoice::STATUS_READY_TO_SHIP : Invoice::STATUS_COLLECTING;
            $action = $approve ? 'تأیید مغایرت توسط مالی' : 'بازگشت برای بررسی مجدد انبار';
            if ($approve) {
                $required = $request['total'] - $request['open_amount'];
                $receipts = $this->receipts->reconciledReceipts($current, $required);
                if (!$seen || !hash_equals(self::receiptVersion($receipts), $seen)) {
                    $this->fail('دریافت‌ها تغییر کرده‌اند. صفحه را تازه و مبالغ را دوباره بررسی کنید.');
                }
                $debits = CustomerLedger::where('reference_type', Invoice::class)->where('reference_id', $current->id)
                    ->where('type', 'debit')->lockForUpdate()->get();
                if ($debits->count() !== 1 || (int) $debits->first()->amount !== $request['old_total']
                    || (int) $debits->first()->customer_id !== (int) $current->customer_id) {
                    $this->fail('سند بدهکاری اولیه نیاز به بررسی دارد. هیچ اصلاحی ثبت نشد.');
                }
                if (!$paymentOnly) {
                    app(InventoryCountFreezeService::class)->assertInvoice($current);
                    $this->warehouse->applyApprovedReduction($current, $request, $actor);
                }
                $terms['dispatch_adjustment'] = [
                    'total'=>$request['total'], 'net'=>$request['total'] - (int) $current->sales_increase,
                    'increase'=>(int) $current->sales_increase, 'open_amount'=>$request['open_amount'],
                    'review_id'=>$id,
                ];
                $terms['approved_receipts'] = $receipts;
                $totalPaid = array_sum(array_column($receipts, 'amount')) + ($terms['customer_credit']['offset'] ?? 0);
                $action .= '، مبلغ '.number_format($current->total).' ریال';
                if ($totalPaid > $current->total) $action .= '، مازاد دریافت '.number_format($totalPaid - $current->total).' ریال';
            } elseif ($paymentOnly) {
                // A rejected payment discrepancy must not unlock shipping.
                $next = Invoice::STATUS_PENDING_COLLECTION;
            }
            unset($terms['review_request']);
            SalesWorkflow::record($order, $actor, $approve ? 'تأیید مجدد مالی' : 'بازگشت از مالی', $reason, $action);
            $order->forceFill(['sales_terms'=>$terms])->save();
            $this->transition($current, $actor, $next, $approve ? 'sale_reconciled' : 'sale_review_returned', $reason);
            if ($approve && $request['total'] !== $request['old_total']) $this->ledger->syncInvoiceDebit($current);
            return $current;
        }, 3);
    }

    public static function receiptVersion(array $rows): string
    {
        return hash('sha256', json_encode(collect($rows)->keyBy('id')->sortKeys()->all(), JSON_THROW_ON_ERROR));
    }

    private function transition(Invoice $invoice, User $actor, string $status, string $action, string $reason): void
    {
        $before = $invoice->status;
        $invoice->forceFill(['status'=>$status, 'status_changed_at'=>now(), 'status_changed_by'=>$actor->id,
            'collection_note'=>trim($reason)] + ($status === Invoice::STATUS_PENDING_COLLECTION ? [
                'warehouse_received_at'=>null, 'warehouse_received_by'=>null,
                'collection_started_at'=>null, 'collection_started_by'=>null,
                'collected_at'=>null, 'collected_by'=>null,
            ] : []))->save();
        $this->history->log($invoice, $action, 'status', $before, $status, $reason, $actor->id);
    }
}
