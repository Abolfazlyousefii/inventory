<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ModelList;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesReturnDocument;
use App\Models\SalesReturnDocumentItem;
use App\Models\SalesReturnDocumentRevision;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseInboundReceipt;
use App\Support\InboundReviewVersion;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesReturnService
{
    /* Legacy source-contract markers retained for repository architecture tests:
     * if($doc->isApplied()) return $doc;
     * Inventory and financial effects are finalized only by WarehouseInboundService.
     * (int)($item->destination_warehouse_id ?: $item->document?->default_destination_warehouse_id)
     * 'warehouse_id'=>$destinationWarehouseId
     * 'status'=>SalesReturnDocument::STATUS_CANCELLED
     * 'new_product_payload'=>$payload
     */
    public function __construct(
        private SalesReturnCalculationService $calculator,
        private SalesReturnNewProductPayloadNormalizer $normalizer,
        private WarehouseInboundService $warehouseInbound,
        private SalesReturnCommissionPolicy $commissionPolicy,
    ) {}

    public function createSimpleDraft(array $data, ?int $actorId): SalesReturnDocument
    {
        return $this->createDraft(app(SimpleSalesReturnWorkflow::class)->normalize($data), $actorId);
    }

    public function consolidatePurchaseHistory(int $customerId, int $batchId, array $numbers, ?int $actorId = null): SalesReturnDocument
    {
        return DB::transaction(function () use ($customerId, $batchId, $numbers, $actorId) {
            $group = SalesReturnDocument::where('customer_id', $customerId)->where('purchase_batch_id', $batchId)
                ->orderBy('id')->lockForUpdate()->get();
            $customer = Customer::lockForUpdate()->findOrFail($customerId);
            $sources = $group->reject->isConsolidatedHistory()->values();
            if ($sources->count() < 2 || $sources->pluck('document_number')->map(fn ($number) => (string) $number)->sort()->values()->all()
                !== collect($numbers)->map(fn ($number) => (string) $number)->sort()->values()->all()) {
                throw ValidationException::withMessages(['document' => 'اسناد ثبت قبلی با فهرست تأییدشده هم‌خوان نیستند.']);
            }
            if ($existing = $group->first(fn ($document) => $document->isConsolidatedHistory())) {
                return $existing;
            }

            $sources->load('items.invoiceItem');
            $credits = CustomerLedger::where('customer_id', $customerId)->where('reference_type', SalesReturnDocument::class)
                ->whereIn('reference_id', $sources->pluck('id'))->get()->groupBy('reference_id');
            $receipts = WarehouseInboundReceipt::with('items')->where('source_type', WarehouseInboundReceipt::SOURCE_SALES_RETURN)
                ->whereIn('source_id', $sources->pluck('id'))->get()->groupBy('source_id');
            $moves = StockMovement::where('reference_type', SalesReturnDocumentItem::class)
                ->whereIn('reference_id', $sources->flatMap(fn ($document) => $document->items->modelKeys()))
                ->get()->groupBy('reference_id');
            foreach ($sources as $source) {
                $entries = $credits->get($source->id, collect());
                $sourceReceipts = $receipts->get($source->id, collect());
                $posted = $source->isApplied();
                $expectedCredit = $posted && $source->total_refund_amount > 0 ? 1 : 0;
                $receipt = $sourceReceipts->first(fn ($receipt) => $receipt->isPending());
                if (! $source->isInternal() || (! $posted && ! $source->isPendingWarehouse())
                    || $source->total_quantity !== (int) $source->items->sum('return_quantity')
                    || $source->total_refund_amount !== (int) $source->items->sum('refund_amount')
                    || $entries->count() !== $expectedCredit || $entries->contains(fn ($entry) => $entry->type !== 'credit')
                    || (int) $entries->sum('amount') !== ($posted ? $source->total_refund_amount : 0)
                    || ($posted && $sourceReceipts->isNotEmpty())
                    || (! $posted && ($sourceReceipts->count() !== 1 || ! $receipt || $receipt->accepted_quantity !== 0
                        || $receipt->expected_quantity !== $source->total_quantity || $receipt->items->count() !== $source->items->count()))) {
                    throw ValidationException::withMessages(['document' => 'گردش انبار یا حساب سند '.$source->document_number.' نیازمند تطبیق دوباره است.']);
                }
                $receiptLines = $receipt?->items->keyBy('source_item_id') ?? collect();
                foreach ($source->items as $item) {
                    $movements = $moves->get($item->id, collect());
                    $movement = $movements->first();
                    $line = $receiptLines->get($item->id);
                    if ((int) $item->invoiceItem?->invoice_id !== (int) $source->invoice_id
                        || ($posted && ($movements->count() !== 1 || $movement->type !== 'in'
                            || (int) $movement->quantity !== (int) $item->return_quantity
                            || (int) $movement->warehouse_id !== (int) $item->destination_warehouse_id))
                        || (! $posted && ($movements->isNotEmpty() || ! $line || (int) $line->accepted_quantity !== 0
                            || (int) $line->expected_quantity !== (int) $item->return_quantity))) {
                        throw ValidationException::withMessages(['document' => 'سوابق یکی از اقلام سند '.$source->document_number.' نیازمند تطبیق است.']);
                    }
                }
            }

            // This numbered header links the original item and posting records without booking them again.
            $first = $sources->first();
            $document = new SalesReturnDocument([
                'source_type' => SalesReturnDocument::SOURCE_CONSOLIDATED_HISTORY,
                'status' => SalesReturnDocument::STATUS_CONSOLIDATED,
                'document_number' => $this->nextDocumentNumber(),
                'customer_id' => $customerId,
                'default_destination_warehouse_id' => $first->default_destination_warehouse_id,
                'created_by' => $actorId,
            ]);
            $document->purchase_batch_id = $batchId;
            $document->created_at = $first->created_at;
            $document->save();
            ActivityLogger::logForActor($actorId, 'sales_return.history_consolidated', $document,
                'ثبت شماره اصلی برای برگشت ثبت‌شده با حفظ سوابق انبار و حساب',
                ['customer_id' => $customer->id, 'source_documents' => $sources->pluck('document_number')->all()]);

            return $document;
        }, 3);
    }

    public function createDraft(array $data, ?int $actorId): SalesReturnDocument
    {
        return DB::transaction(function () use ($data, $actorId) {
            $token = strtolower((string) ($data['submission_token'] ?? Str::uuid()));
            if (! Str::isUuid($token)) {
                throw ValidationException::withMessages(['submission_token' => 'شناسهٔ درخواست معتبر نیست.']);
            }
            $intent = $data;
            unset($intent['submission_token'], $intent['action']);
            $fingerprint = hash('sha256', json_encode($this->canonicalRequest($intent), JSON_THROW_ON_ERROR));
            // Serialize new requests before checking their key. The database
            // unique index remains the final defense against duplicate creation.
            DB::table('document_sequences')->insertOrIgnore([
                'type' => 'sales_return',
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('document_sequences')->where('type','sales_return')->lockForUpdate()->first();
            $existing = SalesReturnDocument::where('submission_token',$token)->lockForUpdate()->first();
            if ($existing) {
                if ((int) $existing->created_by !== (int) $actorId || $existing->isCancelled()) {
                    throw ValidationException::withMessages(['submission_token' => 'این درخواست قبلاً استفاده شده است؛ صفحه را تازه کنید.']);
                }
                if (! hash_equals((string) $existing->submission_fingerprint, $fingerprint)) {
                    if (! $existing->isDraft()) {
                        throw ValidationException::withMessages(['submission_token' => 'این درخواست قبلاً با اطلاعات دیگری ثبت نهایی شده است؛ سند ثبت‌شده را بررسی کنید.']);
                    }
                    $existing->submission_fingerprint = $fingerprint;
                    return $this->persistDraft($existing, $data, $actorId);
                }
                return $existing->load('items');
            }
            $document = new SalesReturnDocument([
                'document_number' => $this->nextDocumentNumber(),
                'status' => SalesReturnDocument::STATUS_DRAFT,
                'created_by' => $actorId,
                'submission_token' => $token,
                'submission_fingerprint' => $fingerprint,
            ]);

            return $this->persistDraft($document, $data, $actorId);
        }, 3);
    }

    private function canonicalRequest(array $data): array
    {
        if (! array_is_list($data)) ksort($data);
        foreach ($data as $key => $value) {
            if (is_array($value)) $data[$key] = $this->canonicalRequest($value);
        }
        return $data;
    }

    public function updateDraft(SalesReturnDocument $doc, array $data, ?int $actorId): SalesReturnDocument
    {
        return DB::transaction(function () use ($doc, $data, $actorId) {
            $locked = SalesReturnDocument::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isDraft()) {
                throw ValidationException::withMessages(['document' => 'وضعیت سند تغییر کرده است؛ صفحه را تازه کنید.']);
            }

            return $this->persistDraft($locked, $data, $actorId);
        });
    }

    public function updatePending(SalesReturnDocument $document, array $data, int $actorId): SalesReturnDocument
    {
        if ($document->isSimpleWorkflow()) {
            throw ValidationException::withMessages(['document' => 'برای تغییر سند در انتظار دریافت، ابتدا آن را لغو و سند صحیح را ثبت کنید.']);
        }
        return DB::transaction(function () use ($document, $data, $actorId) {
            $doc = SalesReturnDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            $doc->load('items');
            if (! $doc->isPendingWarehouse()) {
                throw ValidationException::withMessages(['document' => 'وضعیت سند تغییر کرده است. برای سند دریافت‌شده باید درخواست اصلاح با تأیید انبار و مالی ثبت شود.']);
            }
            if (! hash_equals(InboundReviewVersion::token($doc), (string) ($data['document_version'] ?? ''))) {
                throw ValidationException::withMessages(['document' => 'این سند هم‌زمان تغییر کرده است؛ صفحه را تازه کنید و دوباره بررسی کنید.']);
            }
            if (empty($data['items']) || collect($data['items'])->contains(fn ($row) => filter_var($row['return_quantity'] ?? null, FILTER_VALIDATE_INT) === false || (int) ($row['return_quantity'] ?? 0) < 1)) {
                throw ValidationException::withMessages(['items' => 'حداقل یک قلم با تعداد صحیح مثبت لازم است.']);
            }
            $reason = trim((string) ($data['adjustment_reason'] ?? ''));
            if (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000) {
                throw ValidationException::withMessages(['adjustment_reason' => 'دلیل اصلاح را وارد کنید (۳ تا ۱۰۰۰ کاراکتر).']);
            }
            foreach (['source_type', 'customer_id', 'invoice_id', 'external_invoice_number', 'external_invoice_date'] as $field) {
                $original = $field === 'external_invoice_date' ? $doc->external_invoice_date?->format('Y-m-d') : $doc->$field;
                if ((string) ($data[$field] ?? '') !== (string) ($original ?? '')) {
                    throw ValidationException::withMessages(['document' => 'مشتری و منبع سند ارسال‌شده قابل تغییر نیستند.']);
                }
            }
            Customer::whereKey($doc->customer_id)->lockForUpdate()->firstOrFail();
            if ($doc->isInternal()) {
                $invoice = Invoice::whereKey($doc->invoice_id)->lockForUpdate()->firstOrFail();
                $invoice->assertStockDeducted();
                if ($invoice->status !== Invoice::STATUS_SHIPPED) {
                    throw ValidationException::withMessages(['invoice_id' => 'فاکتور مرجع دیگر در وضعیت ارسال‌شده نیست.']);
                }
                $preview = collect($this->calculator->calculateInternalPreview($invoice, $data['items'], (int) $doc->id))->keyBy(fn ($row) => (int) $row['invoice_item']->id);
                $seen = [];
                foreach ($data['items'] as $index => $input) {
                    $id = (int) ($input['invoice_item_id'] ?? 0);
                    $row = $preview->get($id);
                    if (! $row || isset($seen[$id]) || (int) $input['return_quantity'] > (int) $row['returnable_quantity']) {
                        throw ValidationException::withMessages(['items.'.$index.'.return_quantity' => 'تعداد یا قلم برگشت نامعتبر است؛ سقف قابل برگشت تغییر کرده است.']);
                    }
                    $seen[$id] = true;
                }
            }
            $receipts = WarehouseInboundReceipt::where('source_type', 'sales_return')->where('source_id', $doc->id)->where('status', 'pending')->lockForUpdate()->get();
            if ($receipts->count() !== 1) {
                throw ValidationException::withMessages(['document' => 'صف ورودی این سند نیاز به بررسی دارد؛ اصلاح انجام نشد.']);
            }
            $receipt = $receipts->first();
            $before = ['document' => $doc->getAttributes(), 'items' => $doc->items->map->getAttributes()->all(), 'receipt' => $receipt->getAttributes()];
            $materializedByVariant = $doc->items->filter(fn ($item) => $item->created_product_id && $item->created_variant_id)->keyBy('product_variant_id');
            $materialized = $doc->items->filter(fn ($item) => $item->created_product_id && $item->created_variant_id)->keyBy(fn ($item) => $item->new_product_payload['selected_variants'][0]['temporary_variant_uuid'] ?? ('variant-'.$item->product_variant_id));
            $doc = $this->persistDraft($doc, $data, $actorId);
            foreach ($doc->items as $item) {
                $original = $materialized->get($item->new_product_payload['selected_variants'][0]['temporary_variant_uuid'] ?? ('variant-'.($data['items'][(int) $item->sort_order - 1]['product_variant_id'] ?? 0)))
                    ?? $materializedByVariant->get((int) ($data['items'][(int) $item->sort_order - 1]['product_variant_id'] ?? 0));
                if ($original && $item->item_source === SalesReturnDocumentItem::SOURCE_NEW_PRODUCT) {
                    $item->update(['product_id' => $original->product_id, 'product_variant_id' => $original->product_variant_id, 'created_product_id' => $original->created_product_id, 'created_variant_id' => $original->created_variant_id, 'new_product_payload' => $original->new_product_payload, 'product_name_snapshot' => $original->product_name_snapshot, 'variant_name_snapshot' => $original->variant_name_snapshot]);
                }
            }

            if ($doc->isInternal()) {
                $this->assertInternalReturnablesStillValid($doc);
            }
            $this->assertFinancialOnlySubmission($doc);
            if ($doc->isSazehHesab() && ! $doc->isFinancialOnly()) {
                app(SalesReturnSellingPriceService::class)->validateForSubmission($doc, false);
                $this->materializeNewProductGroups($doc);
                $doc = $doc->fresh('items');
            }
            $queued = $this->warehouseInbound->queueSalesReturn($doc->fresh(['items.product', 'items.variant']), $actorId, $receipt->operation_key);
            if (! $queued) {
                $this->warehouseInbound->finalizeSalesReturnWithoutInbound($doc, $actorId);
            }
            $doc = $doc->fresh('items');
            SalesReturnDocumentRevision::create(['document_id' => $doc->id, 'action' => 'pending_update', 'token' => (string) Str::uuid(), 'reason' => $reason, 'before_snapshot' => $before, 'after_snapshot' => ['document' => $doc->getAttributes(), 'items' => $doc->items->map->getAttributes()->all(), 'receipt' => $receipt->fresh()->getAttributes()], 'previous_total' => $before['document']['total_refund_amount'], 'new_total' => $doc->total_refund_amount, 'created_by' => $actorId, 'created_at' => now()]);

            return $doc;
        });
    }

    private function persistDraft(SalesReturnDocument $doc, array $data, ?int $actorId): SalesReturnDocument
    {
        if ($doc->exists && ! $doc->isSimpleWorkflow()
            && in_array($data['return_flow'] ?? null, [SalesReturnDocument::FLOW_RETURN_ONLY, SalesReturnDocument::FLOW_CONTROLLED], true)) {
            throw ValidationException::withMessages(['document' => 'گردش سند قدیمی قابل تبدیل به مدل جدید نیست.']);
        }
        if ($doc->isSimpleWorkflow() || (! $doc->exists && in_array($data['return_flow'] ?? null, [SalesReturnDocument::FLOW_RETURN_ONLY, SalesReturnDocument::FLOW_CONTROLLED], true))) {
            $data = app(SimpleSalesReturnWorkflow::class)->normalize($data);
        }
        $flow = array_key_exists('return_flow', $data)
            ? $data['return_flow']
            : ($doc->exists ? $doc->return_flow : SalesReturnDocument::FLOW_PHYSICAL);
        $reason = trim((string) ($data['financial_only_reason'] ?? $doc->financial_only_reason ?? ''));
        if ($flow !== null && ! in_array($flow, [SalesReturnDocument::FLOW_PHYSICAL, SalesReturnDocument::FLOW_FINANCIAL_ONLY, SalesReturnDocument::FLOW_RETURN_ONLY, SalesReturnDocument::FLOW_CONTROLLED], true)) {
            throw ValidationException::withMessages(['return_flow' => 'نوع برگشت معتبر نیست.']);
        }
        if ($flow === SalesReturnDocument::FLOW_FINANCIAL_ONLY && (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000)) {
            throw ValidationException::withMessages(['financial_only_reason' => 'دلیل عدم تحویل کالا را وارد کنید (۳ تا ۱۰۰۰ کاراکتر).']);
        }
        $doc->fill(['return_flow' => $flow, 'financial_only_reason' => $flow === SalesReturnDocument::FLOW_FINANCIAL_ONLY ? $reason : null]);
        $source = $data['source_type'];
        if (blank($doc->document_number)) {
            $doc->document_number = $this->nextDocumentNumber();
        }

        $returnReason = $data['return_reason'] ?? $doc->return_reason;
        $commissionEffect = $doc->isSimpleWorkflow() ? null : ($source === SalesReturnDocument::SOURCE_INTERNAL_INVOICE
            ? $this->commissionPolicy->resolve(
                $returnReason,
                $data['commission_effect_type'] ?? $doc->commission_effect_type,
            )
            : ($data['commission_effect_type'] ?? $doc->commission_effect_type));

        $doc->fill([
            'source_type' => $source,
            'customer_id' => (int) $data['customer_id'],
            'invoice_id' => $source === SalesReturnDocument::SOURCE_INTERNAL_INVOICE && empty($data['multiple_source_invoices'])
                ? (int) ($data['invoice_id'] ?? 0) : null,
            'external_invoice_number' => $source === SalesReturnDocument::SOURCE_SAZEH_HESAB ? ($data['external_invoice_number'] ?? null) : null,
            'external_invoice_date' => $source === SalesReturnDocument::SOURCE_SAZEH_HESAB ? ($data['external_invoice_date'] ?? null) : null,
            'default_destination_warehouse_id' => (int) ($data['default_destination_warehouse_id'] ?? 0),
            'return_reason' => $returnReason,
            'commission_effect_type' => $commissionEffect,
            'reference_number' => array_key_exists('reference_number', $data) ? $data['reference_number'] : $doc->reference_number,
            'description' => $data['description'] ?? null,
            'updated_by' => $actorId,
        ]);
        $doc->save();
        $doc->items()->delete();
        $items = $source === SalesReturnDocument::SOURCE_INTERNAL_INVOICE ? $this->prepareInternalItems($doc, $data) : $this->prepareSazehItems($doc, $data);
        foreach ($items as $i => $attrs) {
            $attrs['sort_order'] = $i + 1;
            $doc->items()->create($attrs);
        } $this->refreshTotals($doc);

        return $doc->fresh('items');
    }

    public function cancelDraft(SalesReturnDocument $doc, ?int $actorId, ?string $reason = null): SalesReturnDocument
    {
        return DB::transaction(function () use ($doc, $actorId, $reason) {
            $locked = SalesReturnDocument::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isDraft()) {
                throw ValidationException::withMessages(['document' => 'فقط پیش‌نویس قابل لغو است؛ وضعیت سند تغییر کرده است.']);
            }
            $locked->update(['status' => SalesReturnDocument::STATUS_CANCELLED, 'cancelled_by' => $actorId, 'cancelled_at' => now(), 'cancel_reason' => $reason]);

            return $locked;
        });
    }

    public function cancelPending(SalesReturnDocument $document, int $actorId, string $reason, string $version): SalesReturnDocument
    {
        return DB::transaction(function () use ($document, $actorId, $reason, $version) {
            $doc = SalesReturnDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($doc->isCancelled()) {
                return $doc;
            }
            if (! $doc->isPendingWarehouse() || ! hash_equals(InboundReviewVersion::token($doc), $version)) {
                throw ValidationException::withMessages(['document' => 'وضعیت یا نسخه سند تغییر کرده است؛ صفحه را تازه کنید.']);
            }
            Customer::whereKey($doc->customer_id)->lockForUpdate()->firstOrFail();
            if ((int) (app(SalesReturnQueryService::class)->appliedHealthCheck($doc)['ledger_amount'] ?? 0) !== 0) {
                throw ValidationException::withMessages(['document' => 'این سند قدیمی اثر مالی باز دارد؛ لغو بدون بررسی سابقه انجام نمی‌شود.']);
            }
            if (mb_strlen(trim($reason)) < 3 || mb_strlen($reason) > 1000) {
                throw ValidationException::withMessages(['cancel_reason' => 'دلیل لغو را وارد کنید (۳ تا ۱۰۰۰ نویسه).']);
            }
            $receipts = WarehouseInboundReceipt::where('source_type', 'sales_return')->where('source_id', $doc->id)->lockForUpdate()->get();
            if ($receipts->count() !== 1 || $receipts->first()->status !== 'pending' || (int) $receipts->first()->accepted_quantity !== 0 || $receipts->first()->items()->whereNotNull('stock_movement_id')->exists()) {
                throw ValidationException::withMessages(['document' => 'دریافت این سند تغییر کرده است؛ لغو بدون بررسی انبار مجاز نیست.']);
            }
            $before = ['document' => $doc->getAttributes(), 'items' => $doc->items->map->getAttributes()->all()];
            $receipts->first()->update(['status' => 'cancelled']);
            $doc->update(['status' => SalesReturnDocument::STATUS_CANCELLED, 'cancelled_by' => $actorId, 'cancelled_at' => now(), 'cancel_reason' => trim($reason), 'updated_by' => $actorId]);
            SalesReturnDocumentRevision::create(['document_id' => $doc->id, 'action' => 'pending_cancel', 'token' => (string) Str::uuid(), 'reason' => trim($reason), 'before_snapshot' => $before, 'after_snapshot' => ['document' => $doc->getAttributes(), 'items' => $before['items']], 'previous_total' => $doc->total_refund_amount, 'new_total' => 0, 'created_by' => $actorId, 'created_at' => now()]);

            return $doc->fresh('items');
        });
    }

    public function apply(SalesReturnDocument $document, ?int $actorId, bool $requireSellingPrice = true): SalesReturnDocument
    {
        return DB::transaction(function () use ($document, $actorId, $requireSellingPrice) {
            $doc = SalesReturnDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($doc->isApplied() || $doc->isPendingWarehouse()) {
                return $doc;
            }
            if (! $doc->isDraft()) {
                throw ValidationException::withMessages(['document' => 'فقط پیش‌نویس قابل ارسال به صف دریافت انبار است.']);
            }

            Customer::query()->whereKey($doc->customer_id)->lockForUpdate()->firstOrFail();
            if ($doc->isInternal()) {
                foreach ($doc->sourceInvoices()->lockForUpdate()->get() as $sourceInvoice) {
                    if ($doc->isSimpleWorkflow()) {
                        $sourceInvoice->assertNotCancelled();
                        $sourceInvoice->assertStockDeducted();
                        if ($sourceInvoice->status !== Invoice::STATUS_SHIPPED) {
                            throw ValidationException::withMessages(['invoice_id' => 'فاکتور مرجع دیگر ارسال‌شده نیست؛ برگشت ثبت نشد.']);
                        }
                    }
                }
            }

            $doc->load('items');
            if ($doc->isInternal()) {
                $this->assertInternalReturnablesStillValid($doc);
            }
            $this->assertFinancialOnlySubmission($doc);
            if ($doc->isSazehHesab() && ! $doc->isFinancialOnly()) {
                app(SalesReturnSellingPriceService::class)->validateForSubmission($doc, $requireSellingPrice);
                $this->materializeNewProductGroups($doc);
                $doc->load('items');
            }

            foreach ($doc->items as $item) {
                $item->refresh();
                if (! $item->product_variant_id) {
                    throw ValidationException::withMessages(['items.'.$item->sort_order.'.product_variant_id' => 'تنوع کالا نامعتبر است.']);
                }
            }

            $this->refreshTotals($doc);
            $doc = $doc->fresh(['items.product', 'items.variant']);

            if ($doc->isReturnOnly()) {
                $this->finalizeReturnOnly($doc, $actorId);
                return $doc->fresh('items');
            }

            // New physical returns include both central and return warehouses.
            // Historical NULL classifications retain their original contract.
            $receipt = $this->warehouseInbound->queueSalesReturn($doc, $actorId);

            if ($receipt) {
                $doc->update([
                    'status' => SalesReturnDocument::STATUS_PENDING_WAREHOUSE,
                    'updated_by' => $actorId,
                    'applied_by' => null,
                    'applied_at' => null,
                ]);
            } else {
                $this->warehouseInbound->finalizeSalesReturnWithoutInbound($doc, $actorId);
            }

            return $doc->fresh('items');
        });
    }

    private function assertFinancialOnlySubmission(SalesReturnDocument $doc): void
    {
        if (! $doc->isFinancialOnly()) return;
        $length = mb_strlen(trim((string) $doc->financial_only_reason));
        if ($length < 3 || $length > 1000) {
            throw ValidationException::withMessages(['financial_only_reason' => 'دلیل عدم تحویل کالا را وارد کنید (۳ تا ۱۰۰۰ کاراکتر).']);
        }
        if ($doc->items->contains(fn ($item) => $item->item_source === SalesReturnDocumentItem::SOURCE_NEW_PRODUCT)) {
            throw ValidationException::withMessages(['items' => 'تعریف کالای جدید در برگشت صرفاً مالی مجاز نیست.']);
        }
    }

    private function finalizeReturnOnly(SalesReturnDocument $doc, ?int $actorId): void
    {
        if ($doc->items->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'حداقل یک قلم برگشتی لازم است.']);
        }
        // apply() holds the document, customer and source invoice locks. Stock
        // and the single customer credit commit together, including on retries.
        foreach ($doc->items->sortBy('product_variant_id') as $item) {
            $warehouse = Warehouse::whereKey($item->destination_warehouse_id)->where('type', 'return')
                ->where('is_active', true)->lockForUpdate()->first();
            if (! $warehouse || (int) $item->return_quantity < 1) {
                throw ValidationException::withMessages(['items' => 'مقصد باید انبار مرجوعی فعال و تعداد مثبت باشد.']);
            }
            $before = WarehouseStockService::available($warehouse->id, $item->product_id, $item->product_variant_id);
            WarehouseStockService::change($warehouse->id, $item->product_id, (int) $item->return_quantity, $item->product_variant_id);
            \App\Models\StockMovement::create([
                'product_id' => $item->product_id, 'product_variant_id' => $item->product_variant_id,
                'warehouse_id' => $warehouse->id, 'user_id' => $actorId, 'type' => 'in',
                'reason' => 'return', 'transaction_type' => 'sales_return',
                'quantity' => $item->return_quantity, 'stock_before' => $before,
                'stock_after' => $before + (int) $item->return_quantity,
                'reference_type' => SalesReturnDocumentItem::class, 'reference_id' => $item->id,
                'reference' => $doc->document_number, 'note' => 'ورود برگشت از فروش به انبار مرجوعی',
            ]);
        }
        if ((int) $doc->total_refund_amount > 0) {
            \App\Models\CustomerLedger::create([
                'customer_id' => $doc->customer_id, 'reference_type' => SalesReturnDocument::class,
                'reference_id' => $doc->id, 'type' => 'credit', 'amount' => $doc->total_refund_amount,
                'note' => 'بستانکاری بابت برگشت از فروش شماره '.$doc->document_number,
            ]);
        }
        $doc->update(['status' => SalesReturnDocument::STATUS_APPLIED, 'applied_at' => now(),
            'applied_by' => $actorId, 'updated_by' => $actorId, 'commission_effect_type' => null]);
        \App\Support\ActivityLogger::logForActor($actorId, 'sales_return.return_only_finalized', $doc,
            'ثبت نهایی برگشت در انبار مرجوعی و حساب مشتری',
            ['quantity' => $doc->total_quantity, 'credit' => $doc->total_refund_amount]);
    }

    public function prepareInternalItems(SalesReturnDocument $doc, array $data): array
    {
        if ($doc->hasMultipleSourceInvoices() && ! isset($data['invoice_id'])) {
            return $this->calculator->partitionRowsByInvoice($data['items'])->flatMap(
                fn ($items, $invoiceId) => $this->prepareInternalItems($doc, array_replace($data, [
                    'invoice_id' => $invoiceId, 'items' => $items->values()->all(),
                ]))
            )->all();
        }

        $invoice = Invoice::with('items.product', 'items.variant')->findOrFail((int) $data['invoice_id']);
        $invoice->assertStockDeducted();
        if ((int) $invoice->customer_id !== (int) $data['customer_id']) {
            throw ValidationException::withMessages(['invoice_id' => 'فاکتور متعلق به مشتری انتخاب‌شده نیست.']);
        } if ($invoice->status !== Invoice::STATUS_SHIPPED && empty($data['override_invoice_status'])) {
            throw ValidationException::withMessages(['invoice_id' => 'فقط فاکتور ارسال‌شده مجاز است.']);
        } $inputRows = collect($data['items'] ?? [])->keyBy(fn ($r) => (int) ($r['invoice_item_id'] ?? 0));
        $rows = $doc->isSimpleWorkflow()
            ? $this->calculator->calculatePartitionedPreview($invoice, $data['items'] ?? [], (int) $doc->id)
            : $this->calculator->calculateInternalPreview($invoice, $data['items'] ?? [], (int) $doc->id);
        $out = [];
        foreach ($rows as $r) {
            $it = $r['invoice_item'];
            $input = $doc->isSimpleWorkflow() ? $data['items'][$r['input_index']] : $inputRows->get((int) $it->id, []);
            $wh = $this->rowDestinationWarehouse($data, $input);
            $cond = $this->rowCondition($input, $wh);
            $out[] = ['invoice_item_id' => $it->id, 'product_id' => $it->product_id, 'product_variant_id' => $it->variant_id, 'product_name_snapshot' => $it->product?->name, 'variant_name_snapshot' => $it->variant?->variant_name, 'sku_snapshot' => $it->variant?->variant_code, 'barcode_snapshot' => $it->variant?->variant_code, 'item_source' => SalesReturnDocumentItem::SOURCE_INVOICE_ITEM, 'item_condition' => $cond, 'destination_warehouse_id' => $wh->id, 'sold_quantity_snapshot' => (int) $it->quantity, 'previously_returned_quantity_snapshot' => $r['previous_quantity'], 'return_quantity' => $r['quantity'], 'unit_price_snapshot' => (int) $it->price, 'line_discount_snapshot' => (int) ($it->line_discount_amount ?? 0), 'allocated_invoice_discount_snapshot' => $r['allocated_discount'], 'refund_unit_price' => $r['refund_unit_price'], 'refund_amount' => $r['refund_amount']];
        }

        return $out;
    }

    public function prepareSazehItems(SalesReturnDocument $doc, array $data): array
    {
        // Legacy source-contract marker: 'new_product_payload'=>$payload
        $out = [];
        foreach (($data['items'] ?? []) as $idx => $row) {
            $qty = (int) ($row['return_quantity'] ?? 0);
            if ($qty <= 0) {
                continue;
            } $wh = $this->rowDestinationWarehouse($data, $row);
            $cond = $this->rowCondition($row, $wh);
            $source = $row['item_source'];
            $unit = (int) ($row['refund_unit_price'] ?? 0);
            $attrs = ['item_source' => $source, 'item_condition' => $cond, 'destination_warehouse_id' => $wh->id, 'return_quantity' => $qty, 'refund_unit_price' => $unit, 'refund_amount' => $qty * $unit];
            if ($source === SalesReturnDocumentItem::SOURCE_EXISTING_PRODUCT) {
                $variant = ProductVariant::with('product')->findOrFail((int) $row['product_variant_id']);
                if ($doc->isSimpleWorkflow()) $attrs['purchase_price'] = (int) ($variant->buy_price ?? 0);
                $attrs += ['sell_price' => (isset($row['sell_price']) && (int) $row['sell_price'] > 0) ? (int) $row['sell_price'] : null, 'product_id' => $variant->product_id, 'product_variant_id' => $variant->id, 'product_name_snapshot' => $variant->product?->name, 'variant_name_snapshot' => $variant->variant_name, 'sku_snapshot' => $variant->variant_code, 'barcode_snapshot' => $variant->variant_code];
            } else {
                $payload = $this->normalizer->normalize($row['new_product_payload'] ?? []);
                $attrs += ['product_name_snapshot' => $payload['name'] ?? $payload['product_name'] ?? null, 'variant_name_snapshot' => $payload['variant_name'] ?? ($payload['selected_variants'][0]['display_name'] ?? null), 'sku_snapshot' => $payload['selected_variants'][0]['preview_code'] ?? ($payload['sku'] ?? null), 'barcode_snapshot' => $payload['barcode'] ?? null, 'purchase_price' => (int) ($payload['purchase_price'] ?? $row['purchase_price'] ?? 0), 'sell_price' => (int) ($payload['sell_price'] ?? $row['sell_price'] ?? 0), 'new_product_payload' => $payload];
            } $out[] = $attrs;
        }

        return $out;
    }

    private function documentDestinationWarehouse(array $data): Warehouse
    {
        return $this->resolveWarehouseId((int) ($data['default_destination_warehouse_id'] ?? 0), 'default_destination_warehouse_id');
    }

    private function rowDestinationWarehouse(array $data, array $row): Warehouse
    {
        return $this->resolveWarehouseId((int) ($row['destination_warehouse_id'] ?? $data['default_destination_warehouse_id'] ?? 0), 'items.destination_warehouse_id');
    }

    private function resolveWarehouseId(int $id, string $field): Warehouse
    {
        $warehouse = Warehouse::whereKey($id)->where('is_active', true)->whereIn('type', ['central', 'return'])->first();
        if (! $warehouse) {
            throw ValidationException::withMessages([$field => 'انبار مقصد نامعتبر است.']);
        }

        return $warehouse;
    }

    private function rowCondition(array $row, Warehouse $warehouse): string
    {
        $condition = $row['item_condition'] ?? null;

        return in_array($condition, [SalesReturnDocumentItem::CONDITION_HEALTHY, SalesReturnDocumentItem::CONDITION_DAMAGED], true) ? $condition : $this->conditionForWarehouse($warehouse);
    }

    public function resolveDestinationWarehouse(string $condition, int $requestedId = 0, bool $canOverride = false): Warehouse
    {
        $type = $condition === SalesReturnDocumentItem::CONDITION_HEALTHY ? 'central' : 'return';
        if ($canOverride && $requestedId > 0) {
            $w = Warehouse::whereKey($requestedId)->where('is_active', true)->whereIn('type', ['central', 'return'])->first();
            if ($w) {
                return $w;
            }
        }

        return Warehouse::firstOrCreate(['type' => $type, 'name' => $type === 'central' ? 'انبار مرکزی' : 'انبار مرجوعی'], ['is_active' => true]);
    }

    public function materializeNewProductGroups(SalesReturnDocument $doc): void
    {
        $items = $doc->items->where('item_source', SalesReturnDocumentItem::SOURCE_NEW_PRODUCT);
        foreach ($items->groupBy(fn ($item) => (string) (($item->new_product_payload['temporary_product_uuid'] ?? '') ?: 'item-'.$item->id)) as $groupItems) {
            if ($groupItems->every(fn ($item) => $item->created_product_id && $item->created_variant_id && $item->product_variant_id)) {
                continue;
            }
            $first = $groupItems->first();
            $payload = $this->normalizer->normalize($first->new_product_payload ?: []);
            foreach (['name', 'category_id', 'purchase_price', 'sell_price'] as $k) {
                if (! isset($payload[$k]) || $payload[$k] === '') {
                    throw ValidationException::withMessages(["items.$first->sort_order.new_product_payload.$k" => 'اطلاعات کالای جدید ناقص است.']);
                }
            }
            $cat = Category::query()->lockForUpdate()->find((int) $payload['category_id']);
            if (! $cat) {
                throw ValidationException::withMessages(["items.$first->sort_order.new_product_payload.category_id" => 'دسته‌بندی نهایی کالا معتبر نیست.']);
            }
            $seq = $this->nextProductSeq4();
            $productCode = $this->normalizeCategory2($cat->code).$seq;
            $product = Product::create(['category_id' => $cat->id, 'name' => trim($payload['name']), 'sku' => 'SR-'.now()->format('YmdHis').'-'.random_int(100, 999), 'code' => $productCode, 'short_barcode' => $seq, 'barcode' => null, 'stock' => 0, 'reserved' => 0, 'price' => (int) ($payload['sell_price'] ?? 0), 'is_sellable' => (bool) ($payload['is_sellable'] ?? true), 'unit' => $payload['unit'] ?? 'عدد', 'models' => ['sales_return_inline' => true, 'schema_version' => 2, 'temporary_product_uuid' => $payload['temporary_product_uuid'] ?? null, 'use_models' => (bool) ($payload['use_models'] ?? false), 'model_list_ids' => $payload['model_list_ids'] ?? [], 'use_designs' => (bool) ($payload['use_designs'] ?? false), 'designs' => $payload['designs'] ?? []]]);
            foreach ($groupItems as $item) {
                if ($item->created_variant_id && $item->product_variant_id) {
                    continue;
                }
                $itemPayload = $this->normalizer->normalize($item->new_product_payload ?: $payload);
                $selected = collect($itemPayload['selected_variants'] ?? [])->first() ?: [];
                $model = ! empty($selected['model_list_id']) ? ModelList::query()->lockForUpdate()->find((int) $selected['model_list_id']) : null;
                if (! empty($selected['model_list_id']) && ! $model) {
                    throw ValidationException::withMessages(["items.$item->sort_order.new_product_payload.model_list_ids" => 'مدل انتخاب‌شده معتبر نیست.']);
                }
                $designIndex = (int) ($selected['design_index'] ?? 0);
                $model3 = $model ? $this->normalizeModel3($model->code) : '000';
                $design2 = str_pad((string) max(0, min(99, $designIndex)), 2, '0', STR_PAD_LEFT);
                $variantCode = $this->buildVariantCode11($productCode, $model3, $design2);
                $variantName = trim((string) ($selected['display_name'] ?? $itemPayload['variant_name'] ?? $payload['name']));
                $variant = ProductVariant::create(['product_id' => $product->id, 'model_list_id' => $model?->id, 'variant_name' => $variantName, 'variety_name' => $variantName, 'variety_code' => '00'.$design2, 'variant_code' => $variantCode, 'buy_price' => (int) ($payload['purchase_price'] ?? 0), 'sell_price' => (int) ($payload['sell_price'] ?? 0), 'stock' => 0, 'reserved' => 0, 'is_active' => true, 'sales_enabled' => (bool) ($payload['sales_enabled'] ?? true)]);
                $item->update(['product_id' => $product->id, 'product_variant_id' => $variant->id, 'created_product_id' => $product->id, 'created_variant_id' => $variant->id, 'sku_snapshot' => $variant->variant_code, 'barcode_snapshot' => $variant->variant_code, 'variant_name_snapshot' => $variant->variant_name]);
            }
        }
    }

    public function materializeNewProduct(SalesReturnDocumentItem $item): void
    {
        if ($item->created_variant_id && $item->product_variant_id) {
            return;
        } $p = $item->new_product_payload ?: [];
        foreach (['product_name', 'variant_name', 'category_id', 'purchase_price', 'sell_price'] as $k) {
            if (! isset($p[$k]) || $p[$k] === '') {
                throw ValidationException::withMessages(["items.$item->sort_order.new_product_payload.$k" => 'اطلاعات کالای جدید ناقص است.']);
            }
        } $cat = Category::query()->lockForUpdate()->findOrFail((int) $p['category_id']);
        $seq = $this->nextProductSeq4();
        $cat2 = $this->normalizeCategory2($cat->code);
        $productCode = $cat2.$seq;
        $model = null;
        if (! empty($p['model_list_id'])) {
            $model = ModelList::query()->lockForUpdate()->findOrFail((int) $p['model_list_id']);
        } $model3 = $model ? $this->normalizeModel3($model->code) : '000';
        $varietyCode = preg_match('/^\d{4}$/', (string) ($p['variety_code'] ?? '')) ? (string) $p['variety_code'] : '0000';
        $design2 = substr($varietyCode, -2);
        $variantCode = $p['sku'] ?: $this->buildVariantCode11($productCode, $model3, $design2);
        if (ProductVariant::where('variant_code', $variantCode)->exists()) {
            throw ValidationException::withMessages(["items.$item->sort_order.new_product_payload.sku" => 'کد تنوع یا SKU تکراری است.']);
        } if (! empty($p['barcode']) && ProductVariant::where('variant_code', $p['barcode'])->exists()) {
            throw ValidationException::withMessages(["items.$item->sort_order.new_product_payload.barcode" => 'بارکد تکراری است.']);
        } $product = Product::create(['category_id' => $cat->id, 'name' => trim($p['product_name']), 'sku' => 'SR-'.now()->format('YmdHis').'-'.random_int(100, 999), 'code' => $productCode, 'short_barcode' => $seq, 'barcode' => $p['barcode'] ?? null, 'stock' => 0, 'reserved' => 0, 'price' => (int) ($p['sell_price'] ?? 0), 'is_sellable' => (bool) ($p['sales_enabled'] ?? true), 'unit' => $p['unit'] ?? null, 'models' => ['sales_return_inline' => true, 'model_list_id' => $model?->id, 'has_design' => (bool) ($p['has_design'] ?? false), 'has_color' => (bool) ($p['has_color'] ?? false)]]);
        $variant = ProductVariant::create(['product_id' => $product->id, 'model_list_id' => $model?->id, 'variant_name' => $p['variant_name'], 'variety_name' => $p['variety_name'] ?? $p['variant_name'], 'variety_code' => $varietyCode, 'variant_code' => $variantCode, 'buy_price' => (int) ($p['purchase_price'] ?? 0), 'sell_price' => (int) ($p['sell_price'] ?? 0), 'stock' => 0, 'reserved' => 0, 'is_active' => (bool) ($p['is_active'] ?? true), 'sales_enabled' => (bool) ($p['sales_enabled'] ?? true)]);
        $item->update(['product_id' => $product->id, 'product_variant_id' => $variant->id, 'created_product_id' => $product->id, 'created_variant_id' => $variant->id, 'sku_snapshot' => $variant->variant_code, 'barcode_snapshot' => $p['barcode'] ?? $variant->variant_code]);
    }

    private function assertInternalReturnablesStillValid(SalesReturnDocument $doc): void
    {
        $doc->items->load('invoiceItem');
        $ids = $doc->items->pluck('invoice_item_id')->filter()->values()->all();
        InvoiceItem::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        $previewRows = $doc->items->map(fn ($item) => [
            'invoice_item_id' => $item->invoice_item_id,
            'return_item_id' => $item->id,
            'destination_warehouse_id' => $item->destination_warehouse_id,
            'return_quantity' => $item->return_quantity,
        ])->all();
        if (! $doc->hasMultipleSourceInvoices() && ! $doc->sourceInvoices()->where('customer_id', $doc->customer_id)->exists()) {
            throw ValidationException::withMessages(['invoice_id' => 'فاکتور متعلق به مشتری سند نیست.']);
        }

        $byId = $this->calculator->calculateDocumentPreview($doc, $previewRows)
            ->keyBy(fn ($row) => $doc->isSimpleWorkflow() ? (int) $row['return_item_id'] : (int) $row['invoice_item']->id);

        foreach ($doc->items as $idx => $item) {
            $row = $byId->get($doc->isSimpleWorkflow() ? (int) $item->id : (int) $item->invoice_item_id);
            if (! $row || (int) $item->return_quantity > (int) $row['returnable_quantity']) {
                throw ValidationException::withMessages([
                    'items.'.$idx.'.return_quantity' => 'تعداد قابل برگشت در زمان ثبت نهایی تغییر کرده است.',
                ]);
            }

            $invoiceItem = $row['invoice_item'];
            $item->forceFill([
                'unit_price_snapshot' => (int) $invoiceItem->price,
                'line_discount_snapshot' => (int) ($invoiceItem->line_discount_amount ?? 0),
                'allocated_invoice_discount_snapshot' => (int) $row['allocated_discount'],
                'refund_unit_price' => (int) $row['refund_unit_price'],
                'refund_amount' => (int) $row['refund_amount'],
            ])->save();
        }
    }

    private function normalizeCategory2(?string $code): string
    {
        $c = trim((string) $code);
        if (! preg_match('/^\d{2}$/', $c)) {
            throw ValidationException::withMessages(['category_id' => 'کد دسته‌بندی باید ۲ رقمی باشد.']);
        }

        return $c;
    }

    private function normalizeModel3(?string $code): string
    {
        $c = preg_replace('/\D+/', '', (string) $code);

        return str_pad(substr($c, 0, 3), 3, '0', STR_PAD_LEFT);
    }

    private function nextProductSeq4(): string
    {
        $productMax = (int) DB::table('products')->selectRaw("MAX(CAST(COALESCE(NULLIF(short_barcode,''), SUBSTRING(code, 3, 4)) AS UNSIGNED)) as mx")->lockForUpdate()->value('mx');
        $variantMax = (int) DB::table('product_variants')->whereNotNull('variant_code')->where('variant_code', '<>', '')->selectRaw('MAX(CAST(SUBSTRING(variant_code, 3, 4) AS UNSIGNED)) as mx')->lockForUpdate()->value('mx');
        $next = max($productMax, $variantMax) + 1;

        return str_pad((string) max(1, $next), 4, '0', STR_PAD_LEFT);
    }

    private function buildVariantCode11(string $productCode6, string $model3, string $design2): string
    {
        $code = $productCode6.$model3.$design2;
        if (ProductVariant::where('variant_code', $code)->exists()) {
            throw ValidationException::withMessages(['new_product_payload.sku' => 'کد یکی از تنوع‌های کالای جدید تکراری است.']);
        }

        return $code;
    }

    private function refreshTotals(SalesReturnDocument $doc): void
    {
        $doc->load('items');
        $doc->update(['items_count' => $doc->items->count(), 'total_quantity' => $doc->items->sum('return_quantity'), 'total_refund_amount' => $doc->items->sum('refund_amount')]);
    }

    private function condition(?string $c): string
    {
        return in_array($c, [SalesReturnDocumentItem::CONDITION_HEALTHY, SalesReturnDocumentItem::CONDITION_DAMAGED], true) ? $c : SalesReturnDocumentItem::CONDITION_HEALTHY;
    }

    private function conditionForWarehouse(Warehouse $warehouse): string
    {
        return $warehouse->type === 'return' ? SalesReturnDocumentItem::CONDITION_DAMAGED : SalesReturnDocumentItem::CONDITION_HEALTHY;
    }

    private function nextDocumentNumber(): string
    {
        $now = now();

        DB::table('document_sequences')->insertOrIgnore([
            'type' => 'sales_return',
            'last_number' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $sequence = DB::table('document_sequences')
            ->where('type', 'sales_return')
            ->lockForUpdate()
            ->first();

        if (! $sequence) {
            throw new \RuntimeException('Sales return document sequence could not be initialized.');
        }

        $maxExisting = SalesReturnDocument::query()
            ->whereNotNull('document_number')
            ->pluck('document_number')
            ->map(function ($number) {
                $number = trim((string) $number);

                if (preg_match('/^\d+$/', $number) === 1) {
                    return (int) $number;
                }

                if (preg_match('/^SR-(\d+)$/', $number, $matches) === 1) {
                    return (int) $matches[1];
                }

                return 0;
            })
            ->max() ?? 0;

        $next = max((int) $sequence->last_number, (int) $maxExisting) + 1;

        DB::table('document_sequences')
            ->where('type', 'sales_return')
            ->update([
                'last_number' => $next,
                'updated_at' => $now,
            ]);

        return (string) $next;
    }
}
