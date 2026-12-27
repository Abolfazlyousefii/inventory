<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Invoice;
use App\Models\ShippingMethod;
use App\Services\InventoryCountFreezeService;
use App\Services\NotificationService;
use App\Services\SalesHavalehHistoryService;
use App\Services\SalesWorkflow\DispatchFreight;
use App\Services\SalesWorkflow\DispatchReview;
use App\Services\SalesWorkflow\SaleDiscrepancy;
use App\Support\PageAccessCatalog;
use App\Support\SalesActivityFormat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use App\Support\{DispatchQueue, PhoneNormalizer};
use App\Services\SalesPrintDocumentService;
use App\Services\SalesWorkflow\DispatchGuard;

class WarehouseShippingController extends Controller
{
    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly DispatchGuard $guard,
    ) {}

    private function page(string $view, array $data)
    {
        return response()->view('warehouse.shipping.'.$view, $data)->header('Cache-Control', 'private, no-store');
    }

    public function index(DispatchQueue $queue)
    {
        return $this->page('index', $queue->listing());
    }

    public function inspect(string $uuid, DispatchQueue $queue)
    {
        $invoice = DispatchQueue::outgoing()->where('uuid', $uuid)
            ->with(['customer', 'items.product', 'items.variant', 'seller:id,name', 'collectedBy:id,name',
                'preinvoiceOrder.seller:id,name', 'preinvoiceOrder.creator:id,name'])->first();
        if (!$invoice) {
            return redirect()->route('warehouse.shipping.index', $queue->context())
                ->withErrors(['dispatch' => 'این فاکتور دیگر در صف آمادهٔ ارسال نیست.']);
        }

        $shippingMethods = $this->guard->methods()->sortBy('name')->values();
        return $this->page('inspect', compact('invoice', 'shippingMethods') + [
            'version' => $this->guard->version($invoice, $shippingMethods),
            'context' => $queue->context(),
        ] + $this->guard->destination($invoice) + $this->guard->warnings($invoice));
    }

    public function receipt(string $uuid, DispatchQueue $queue)
    {
        $invoice = DispatchQueue::shipped()->where('uuid', $uuid)
            ->with(['dispatchReceipt', 'dispatchShippingMethod:id,name', 'shippedBy:id,name'])->firstOrFail();
        return $this->page('receipt', [
            'invoice' => $invoice, 'receipt' => $invoice->dispatchReceipt, 'context' => $queue->context(),
        ]);
    }

    public function sheet(string $uuid, DispatchQueue $queue, SalesPrintDocumentService $print)
    {
        $invoice = Invoice::query()->where('uuid', $uuid)->whereNull('cancelled_at')
            ->where(fn ($q) => $q
                ->where(fn ($ready) => $ready->where('status', Invoice::STATUS_READY_TO_SHIP)->whereNull('shipped_at'))
                ->orWhere(fn ($sent) => $sent->where('status', Invoice::STATUS_SHIPPED)->whereNotNull('shipped_at')))
            ->with('dispatchReceipt')->firstOrFail();
        $printData = $print->invoiceData($invoice, 'warehouse');
        $printData['warehouseSlip'] = true;
        $printData['backUrl'] = route('warehouse.shipping.index', $queue->context());
        $printData['shipping']['method'] = $invoice->dispatchReceipt?->method_name
            ?? $invoice->dispatchShippingMethod?->name ?? $printData['shipping']['method'];
        if (!$invoice->dispatchReceipt && blank($invoice->customer_address)) {
            $printData['customer']['address'] = $invoice->shipped_at ? 'در سند ارسال ثبت نشده'
                : (filled($invoice->display_customer_address)
                    ? 'پیشنهاد از پرونده، نیازمند تأیید — '.$invoice->display_customer_address
                    : 'نیازمند تعیین مقصد');
        }
        return response()->view('prints.warehouse-sheet', compact('printData'))->header('Cache-Control', 'private, no-store');
    }

    public function incoming(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $invoices = DispatchQueue::incoming()->orderBy('id')->paginate(20, [
            'id', 'uuid', 'customer_name', 'customer_address', 'status',
        ]);

        return response()->json([
            'data' => $invoices->getCollection()->map(fn (Invoice $invoice) => [
                'uuid' => $invoice->uuid,
                'customer_name' => trim((string) $invoice->customer_name) ?: 'مشتری بدون نام',
                'status' => $invoice->status,
                'status_label' => match ($invoice->status) {
                    Invoice::STATUS_PENDING_COLLECTION => 'در انتظار جمع‌آوری',
                    Invoice::STATUS_WAREHOUSE_RECEIVED => 'دریافت‌شده در انبار',
                    default => 'در حال جمع‌آوری',
                },
                // Use the invoice snapshot; do not substitute a later customer address.
                'address' => trim((string) $invoice->customer_address) ?: null,
            ])->values(),
            'total' => $invoices->total(),
            'next_page' => $invoices->hasMorePages() ? $invoices->currentPage() + 1 : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function ship(Request $request, string $uuid): RedirectResponse
    {
        // Leave an empty field empty. Only an explicit zero means no freight.
        $normalized = [];
        foreach (['packages','tracking_code'] as $field) {
            if (is_string($request->input($field))) {
                $normalized[$field] = PhoneNormalizer::normalizeDigits(trim($request->input($field)));
            }
        }
        if ($request->filled('shipping_cost')) {
            $normalized['shipping_cost'] = $this->normalizeUnsignedInteger($request->input('shipping_cost'));
        }
        $request->merge($normalized);
        $validated = $request->validate([
            'shipping_method_id' => ['required','integer','exists:shipping_methods,id'],
            'shipping_cost' => ['required','integer','min:0','max:999999999999999'],
            'shipping_note' => ['nullable','string','max:2000'],
            'packages' => ['required','integer','between:1,9999'],
            'tracking_code' => ['nullable','string','max:100'],
            'address' => ['nullable','string','max:1000'],
        ], [
            'shipping_method_id.*' => 'روش ارسال را انتخاب کنید.',
            'shipping_cost.*' => 'کرایه را به ریال وارد کنید یا «بدون کرایه» را انتخاب کنید.',
            'packages.*' => 'تعداد بسته باید بین ۱ تا ۹۹۹۹ باشد.',
            'tracking_code.*' => 'کد رهگیری حداکثر ۱۰۰ نویسه است.',
            'address.*' => 'نشانی حداکثر ۱۰۰۰ نویسه است.',
            'shipping_note.*' => 'یادداشت ارسال حداکثر ۲۰۰۰ نویسه است.',
        ]);
        [$invoice, $method] = DB::transaction(function () use ($uuid, $validated, $request) {
            $freeze = app(InventoryCountFreezeService::class);
            $freeze->fence();
            $invoice = $this->lockReadyInvoice($uuid);
            $freeze->assertDispatchFromCentral($invoice);
            $methods = $this->guard->verify($invoice, $request->input('version'));
            $method = $methods->find((int) $validated['shipping_method_id']);
            if (!$method) {
                throw ValidationException::withMessages(['shipping_method_id' => 'روش ارسال تغییر کرده است. دوباره انتخاب کنید.']);
            }
            $type = $method->dispatchType();
            $address = null;
            $source = 'pickup';
            if ($type !== 'pickup') {
                $request->validate([
                    'address' => ['required', 'string', 'max:1000', 'regex:/[\p{L}\p{N}]/u'],
                    'address_confirmed' => ['accepted'],
                ], ['address.*' => 'نشانی تحویل را وارد کنید.', 'address_confirmed.*' => 'نشانی گیرنده را تأیید کنید.']);
                $address = trim($validated['address']);
                $suggestion = $this->guard->destination($invoice);
                $source = PhoneNormalizer::normalizeDigits($address) === PhoneNormalizer::normalizeDigits($suggestion['destination'])
                    ? $suggestion['addressSource'] : 'manual';
            }

            $before = (int) $invoice->total;
            $cost = (int) $validated['shipping_cost'];
            app(DispatchReview::class)->assertReceipts($invoice);
            app(DispatchFreight::class)->check($invoice, true);
            $actor = $request->user();
            $sentAt = now();
            $invoice->forceFill([
                'shipping_method_id' => $method->id,
                // New sales keep all freight on the dispatch receipt. Preserve legacy cost reporting.
                ...($invoice->usesDispatchFreight() ? [] : ['shipping_cost' => $type === 'collect' ? 0 : $cost]),
                'shipping_note' => $validated['shipping_note'] ?? null,
                'shipped_at' => $sentAt, 'shipped_by' => $actor->id,
                'status' => Invoice::STATUS_SHIPPED, 'status_changed_at' => $sentAt, 'status_changed_by' => $actor->id,
            ])->save();
            $receipt = $invoice->dispatchReceipt()->create([
                'recipient' => $invoice->customer_name ?: $invoice->customer?->display_name,
                'mobile' => $invoice->customer_mobile ?: $invoice->customer?->mobile,
                'address' => $address, 'address_source' => $source,
                'method_name' => $method->name, 'method_type' => $type,
                'freight' => $cost, 'charged' => 0, 'packages' => $validated['packages'],
                'tracking_code' => $validated['tracking_code'] ?? null,
                'operator_id' => $actor->id, 'operator_name' => (string) $actor->name, 'dispatched_at' => $sentAt,
            ]);
            $invoice->setRelation('dispatchReceipt', $receipt);
            $description = 'ارسال فاکتور ثبت شد. '.$method->name.'، '.$receipt->packages.' بسته';
            if ($type === 'collect') $description .= '، پس‌کرایه با گیرنده';
            if ($invoice->shipping_note) $description .= ' — '.$invoice->shipping_note;
            app(SalesHavalehHistoryService::class)->log($invoice, 'invoice_shipped', 'status',
                Invoice::STATUS_READY_TO_SHIP, Invoice::STATUS_SHIPPED, $description, $actor->id);
            ActivityLog::create([
                'user_id' => $actor->id, 'action' => 'invoice_shipped', 'subject_type' => Invoice::class,
                'subject_id' => $invoice->id, 'description' => 'ارسال فاکتور ثبت شد.',
                'properties' => [
                    'invoice_uuid' => $invoice->uuid, 'shipping_method_id' => $method->id,
                    'shipping_method_name' => $method->name, 'shipping_cost' => $cost,
                    'dispatch_type' => $type, 'receipt_id' => $receipt->id, 'freight_charged' => $receipt->charged,
                    'invoice_total_before_freight' => $before, 'invoice_total' => (int) $invoice->total,
                ],
                'occurred_at' => $sentAt,
            ]);
            return [$invoice, $method];
        }, 3);

        $this->notifySeller($invoice, $method);
        return redirect()->route('warehouse.shipping.receipt', ['invoice' => $invoice->uuid] + (new DispatchQueue($request))->context())
            ->with('success', 'ارسال فاکتور ثبت شد.');
    }

    private function lockReadyInvoice(string $uuid): Invoice
    {
        $invoice = Invoice::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
        $invoice->assertNotCancelled();
        $invoice->assertStockDeducted();
        abort_if($invoice->status !== Invoice::STATUS_READY_TO_SHIP || $invoice->shipped_at || $invoice->cancelled_at,
            422, 'این فاکتور در وضعیت آماده ارسال نیست.');
        return $invoice;
    }

    public function returnToCollection(Request $request, string $uuid): RedirectResponse
    {
        return $this->refer($request, $uuid, false);
    }

    public function referToFinance(Request $request, string $uuid): RedirectResponse
    {
        return $this->refer($request, $uuid, true);
    }

    private function refer(Request $request, string $uuid, bool $finance): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor && PageAccessCatalog::userCanRoute($actor, 'warehouse.shipping.ship'), 403);
        $reason = $request->validate(['reason' => 'required|string|min:3|max:1000'], [
            'reason.*' => 'علت ارجاع را در ۳ تا ۱۰۰۰ نویسه وارد کنید.',
        ])['reason'];

        DB::transaction(function () use ($uuid, $actor, $reason, $finance, $request) {
            $invoice = $this->lockReadyInvoice($uuid);
            abort_unless($invoice->hasApprovedSalesTerms(), 422, 'این فاکتور متعلق به روند جدید فروش نیست.');
            $this->guard->verify($invoice, $request->input('version'));
            if ($finance) {
                app(SaleDiscrepancy::class)->report($invoice, $actor, 'payment', $reason);
                return;
            }
            $invoice->forceFill([
                'status' => Invoice::STATUS_PENDING_COLLECTION, 'status_changed_at' => now(), 'status_changed_by' => $actor->id,
                'warehouse_received_at' => null, 'warehouse_received_by' => null,
                'collection_started_at' => null, 'collection_started_by' => null, 'collected_at' => null, 'collected_by' => null,
                'collection_note' => $reason,
            ])->save();
            app(SalesHavalehHistoryService::class)->log($invoice, 'dispatch_returned_to_collection', 'status',
                Invoice::STATUS_READY_TO_SHIP, Invoice::STATUS_PENDING_COLLECTION, 'بازگشت از ارسال به جمع‌آوری — '.$reason, $actor->id);
        }, 3);

        return redirect()->route('warehouse.shipping.index', (new DispatchQueue($request))->context())->with('success',
            $finance ? 'ارسال متوقف و فاکتور برای بررسی به مالی ارجاع شد.' : 'فاکتور به صف جمع‌آوری بازگشت.');
    }

    private function normalizeUnsignedInteger(mixed $value): int
    {
        if ($value !== null && !is_string($value) && !is_int($value)) {
            return -1;
        }
        $value = trim((string) $value);

        if ($value === '') {
            return -1;
        }

        $persian = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $english = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
        $value = str_replace($persian, $english, $value);
        if (preg_match('/^[0-9]{1,3}(?:[,٬، ][0-9]{3})+$/uD', $value)) {
            $value = str_replace([',', '٬', '،', ' '], '', $value);
        }

        return ctype_digit($value) ? (int) $value : -1;
    }

    private function notifySeller(?Invoice $invoice, ?ShippingMethod $shippingMethod): void
    {
        if (! $invoice || ! $shippingMethod) {
            return;
        }

        try {
            $sellerId = $invoice->effective_seller_id;

            if (! $sellerId) {
                return;
            }

            $this->notificationService->notifyUserAfterCommit(
                (int) $sellerId,
                'invoice_shipped',
                'فاکتور مشتری شما ارسال شد',
                SalesActivityFormat::fa('فاکتور شماره «' . $invoice->uuid . '» برای مشتری «' . ($invoice->customer_name ?: '---') . '» ارسال شد. روش ارسال ' . $shippingMethod->name . ($invoice->dispatchReceipt->method_type === 'collect' ? ' با پس‌کرایهٔ گیرنده ' : ' با کرایهٔ ') . number_format($invoice->dispatchReceipt->freight) . ' ریال.'),
                route('vouchers.sales.show', $invoice->uuid),
                ['level' => 'success', 'priority' => 'important', 'data' => ['document_type' => 'فاکتور', 'shipping_method' => $shippingMethod->name, 'shipping_cost' => $invoice->dispatchReceipt->freight, 'freight_charged' => $invoice->dispatchReceipt->charged], 'notifiable_type' => Invoice::class, 'notifiable_id' => $invoice->id, 'unique_key' => 'invoice_shipped:' . $invoice->id]
            );
        } catch (\Throwable $e) {
            Log::warning('Shipping notification failed', [
                'invoice_id' => $invoice->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
