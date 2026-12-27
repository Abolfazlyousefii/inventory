<?php

namespace App\Services;

use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\SalesReturnDocument;
use App\Models\SalesReturnDocumentItem;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseInboundReceipt;
use App\Models\WarehouseInboundReceiptItem;
use App\Services\Commissions\CommissionReturnSyncOutboxService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WarehouseInboundService
{
    public const TRANSACTION_TYPE = 'warehouse_inbound_receipt';

    public function __construct(
        private readonly SalesReturnCalculationService $salesReturnCalculator,
        private readonly CommissionReturnSyncOutboxService $commissionReturnOutbox,
    ) {}

    public function queueSalesReturn(SalesReturnDocument $document, ?int $actorId, string $operationKey = 'initial'): ?WarehouseInboundReceipt
    {
        return DB::transaction(function () use ($document, $actorId, $operationKey) {
            $locked = SalesReturnDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();

            return $this->queueSalesReturnLocked($locked, $actorId, $operationKey);
        });
    }

    private function queueSalesReturnLocked(SalesReturnDocument $document, ?int $actorId, string $operationKey): ?WarehouseInboundReceipt
    {
        if ($document->isInternal()) {
            $document->sourceInvoices()->get()->each->assertStockDeducted();
        }
        $existing = WarehouseInboundReceipt::query()
            ->where('source_type', WarehouseInboundReceipt::SOURCE_SALES_RETURN)
            ->where('source_id', $document->id)
            ->where('operation_key', $operationKey)
            ->lockForUpdate()
            ->latest('id')
            ->first();

        $document->loadMissing(['items.product', 'items.variant', 'invoice:id,customer_name']);

        $centralWarehouseId = WarehouseStockService::centralWarehouseId();

        if (in_array($document->return_flow, [SalesReturnDocument::FLOW_PHYSICAL, SalesReturnDocument::FLOW_CONTROLLED], true)) {
            $destinations = $document->items->where('return_quantity', '>', 0)->pluck('destination_warehouse_id')->unique();
            $valid = Warehouse::whereIn('id', $destinations)->where('is_active', true)->whereIn('type', ['central', 'return'])->count();
            if ($destinations->isEmpty() || $valid !== $destinations->count()) {
                throw ValidationException::withMessages(['items' => 'مقصد برگشت فیزیکی باید انبار مرکزی یا مرجوعی معتبر و فعال باشد.']);
            }
        }

        $lines = $document->items
            ->filter(fn(SalesReturnDocumentItem $item) => ! $document->isFinancialOnly()
                && (int) $item->return_quantity > 0
                && (in_array($document->return_flow, [SalesReturnDocument::FLOW_PHYSICAL, SalesReturnDocument::FLOW_CONTROLLED], true)
                    || (int) $item->destination_warehouse_id === (int) $centralWarehouseId))
            ->map(function (SalesReturnDocumentItem $item) {
                return [
                    'source_item_type' => SalesReturnDocumentItem::class,
                    'source_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'product_name_snapshot' => $item->product_name_snapshot ?: $item->product?->name,
                    'variant_name_snapshot' => $item->variant_name_snapshot ?: $item->variant?->variant_name,
                    'sku_snapshot' => $item->sku_snapshot ?: $item->variant?->variant_code,
                    'expected_quantity' => (int) $item->return_quantity,
                    'suggested_warehouse_id' => (int) $item->destination_warehouse_id,
                    'condition' => $item->item_condition,
                    'reason' => 'sales_return',
                    'source_meta' => [
                        'invoice_item_id' => $item->invoice_item_id,
                        'sold_quantity' => $item->sold_quantity_snapshot,
                        'previously_finalized_returned_quantity' => $item->previously_returned_quantity_snapshot,
                        'historical_unit_price' => $item->unit_price_snapshot,
                        'refund_unit_price' => $item->refund_unit_price,
                        'refund_amount' => $item->refund_amount,
                    ],
                    'note' => null,
                ];
            })->values()->all();

        if ($existing) {
            return $this->syncSalesReturnReceipt($existing, $lines, $actorId, $document);
        }

        if ($lines === []) {
            return null;
        }

        return $this->createReceipt(
            WarehouseInboundReceipt::SOURCE_SALES_RETURN,
            (int) $document->id,
            $operationKey,
            (string) $document->document_number,
            $lines,
            $actorId,
            $document->description,
            [
                'customer_id' => $document->customer_id,
                'customer_name' => $document->invoice?->customer_name,
                'invoice_id' => $document->invoice_id,
                'return_reason' => $document->return_reason,
                'controlled_return' => $document->return_flow === SalesReturnDocument::FLOW_CONTROLLED,
            ]
        );
    }

    private function syncSalesReturnReceipt(
        WarehouseInboundReceipt $receipt,
        array $lines,
        ?int $actorId,
        SalesReturnDocument $document
    ): ?WarehouseInboundReceipt {
        if (! $receipt->isPending()) {
            return $receipt;
        }

        if ($lines === []) {
            $receipt->update(['status' => WarehouseInboundReceipt::STATUS_CANCELLED, 'cancelled_by' => $actorId, 'cancelled_at' => now(), 'review_note' => 'لغو ورودی پس از اصلاح گارانتی؛ سند دیگر قلم ورودی فیزیکی ندارد.']);

            return null;
        }

        $sourceIds = collect($lines)->pluck('source_item_id')->map(fn($id) => (int) $id)->all();

        $receipt->items()
            ->whereNotIn('source_item_id', $sourceIds)
            ->delete();

        foreach ($lines as $line) {
            $item = $receipt->items()->where('source_item_id', $line['source_item_id'])->first();

            if ($item) {
                $item->update([
                    'expected_quantity' => $line['expected_quantity'],
                    'suggested_warehouse_id' => $line['suggested_warehouse_id'],
                    'condition' => $line['condition'],
                    'source_meta' => $line['source_meta'],
                ]);

                continue;
            }

            $receipt->items()->create($line);
        }

        $receipt->update([
            'expected_quantity' => (int) collect($lines)->sum('expected_quantity'),
            'request_note' => $document->description,
            'source_meta' => array_merge($receipt->source_meta ?? [], ['return_version' => \App\Support\InboundReviewVersion::token($document), 'return_reason' => $document->return_reason]),
            'updated_at' => now(),
        ]);

        return $receipt->fresh('items');
    }

    public function queueInvoiceCancellation(Invoice $invoice, ?int $actorId, ?string $note = null, ?array $releasedShares = null): WarehouseInboundReceipt
    {
        Invoice::findOrFail($invoice->id)->assertStockDeducted();
        $existing = WarehouseInboundReceipt::query()
            ->where('source_type', WarehouseInboundReceipt::SOURCE_INVOICE_CANCEL)
            ->where('source_id', $invoice->id)
            ->lockForUpdate()
            ->latest('id')
            ->first();

        if ($existing && $existing->status !== WarehouseInboundReceipt::STATUS_CANCELLED) {
            if (!$existing->isPending() || $releasedShares !== null) {
                throw ValidationException::withMessages(['invoice' => 'رسید قبلی لغو فاکتور نیاز به بررسی انبار دارد.']);
            }
            return $existing;
        }

        $invoice->loadMissing(['items.product', 'items.variant']);
        $centralWarehouseId = WarehouseStockService::centralWarehouseId();
        $lines = $invoice->items->filter(fn(InvoiceItem $item) => (int) $item->quantity > 0)->map(function (InvoiceItem $item) use ($centralWarehouseId) {
            return $this->invoiceItemLine($item, (int) $item->quantity, $centralWarehouseId, 'برگشت موجودی بابت لغو فاکتور', 'invoice_cancelled');
        })->values()->all();

        return $this->createReceipt(
            WarehouseInboundReceipt::SOURCE_INVOICE_CANCEL,
            (int) $invoice->id,
            // A reversal preserves the old, cancelled receipt for audit.
            $existing ? 'cancel-'.$existing->id : 'cancel',
            (string) $invoice->uuid,
            $lines,
            $actorId,
            $note,
            [
                'customer_id' => $invoice->customer_id,
                'customer_name' => $invoice->customer_name,
                'cancellation_reason' => $invoice->cancellation_reason,
                'released_receipt_shares' => $releasedShares,
            ]
        );
    }

    public function queueInvoiceAdjustment(
        Invoice $invoice,
        array $lines,
        ?int $actorId,
        string $reason,
        ?string $operationKey = null
    ): ?WarehouseInboundReceipt {
        Invoice::findOrFail($invoice->id)->assertStockDeducted();
        $lines = collect($lines)
            ->filter(fn(array $line) => (int) ($line['expected_quantity'] ?? 0) > 0)
            ->values()
            ->all();

        if ($lines === []) {
            return null;
        }

        $operationKey ??= $this->adjustmentOperationKey($invoice, $lines, $reason);
        $existing = WarehouseInboundReceipt::query()
            ->where('source_type', WarehouseInboundReceipt::SOURCE_INVOICE_ADJUSTMENT)
            ->where('source_id', $invoice->id)
            ->where('operation_key', $operationKey)
            ->lockForUpdate()
            ->first();
        if ($existing) {
            return $existing;
        }

        return $this->createReceipt(
            WarehouseInboundReceipt::SOURCE_INVOICE_ADJUSTMENT,
            (int) $invoice->id,
            $operationKey,
            (string) $invoice->uuid,
            $lines,
            $actorId,
            $reason,
            [
                'customer_id' => $invoice->customer_id,
                'customer_name' => $invoice->customer_name,
                'edit_reason' => $reason,
            ]
        );
    }

    /** @deprecated Kept for callers deployed before the source rename. */
    public function queueFinanceAdjustment(Invoice $invoice, array $lines, ?int $actorId, string $reason): ?WarehouseInboundReceipt
    {
        return $this->queueInvoiceAdjustment($invoice, $lines, $actorId, $reason);
    }

    public function invoiceItemLine(
        InvoiceItem $item,
        int $quantity,
        ?int $warehouseId = null,
        ?string $note = null,
        string $reason = 'invoice_correction',
        array $sourceMeta = []
    ): array {
        $item->loadMissing(['product', 'variant']);

        return [
            'source_item_type' => InvoiceItem::class,
            'source_item_id' => $item->id,
            'product_id' => $item->product_id,
            'product_variant_id' => $item->variant_id,
            'product_name_snapshot' => $item->product?->name,
            'variant_name_snapshot' => $item->variant?->variant_name,
            'sku_snapshot' => $item->variant?->variant_code,
            'expected_quantity' => max(0, $quantity),
            'suggested_warehouse_id' => $item->source_warehouse_id ?: ($warehouseId ?: WarehouseStockService::centralWarehouseId()),
            'condition' => SalesReturnDocumentItem::CONDITION_HEALTHY,
            'reason' => $reason,
            'source_meta' => $sourceMeta + [
                'invoice_id' => $item->invoice_id,
                'invoice_item_id' => $item->id,
                'historical_unit_price' => $item->price,
                'line_discount' => $item->line_discount_amount ?? 0,
                'original_quantity' => $item->quantity,
            ],
            'note' => $note,
        ];
    }

    public function receive(WarehouseInboundReceipt $receipt, array $submittedItems, int $actorId, ?string $reviewNote = null, ?string $expectedVersion = null): WarehouseInboundReceipt
    {
        return DB::transaction(function () use ($receipt, $submittedItems, $actorId, $reviewNote, $expectedVersion) {
            $freeze = app(InventoryCountFreezeService::class);
            $freeze->fence();
            // Lock source invoice before receipt, preserving the existing lock order.
            $sourceInvoice = null;
            $salesSourceInvoices = collect();
            if ($receipt->source_type === WarehouseInboundReceipt::SOURCE_SALES_RETURN) {
                $source = SalesReturnDocument::whereKey($receipt->source_id)->lockForUpdate()->firstOrFail();
                \App\Models\Customer::whereKey($source->customer_id)->lockForUpdate()->firstOrFail();
                if ($source->isInternal()) {
                    $salesSourceInvoices = $source->sourceInvoices()->lockForUpdate()->get();
                    foreach ($salesSourceInvoices as $invoice) {
                        if ($source->isSimpleWorkflow()) {
                            $invoice->assertNotCancelled();
                            if ($invoice->status !== Invoice::STATUS_SHIPPED) {
                                throw ValidationException::withMessages(['receipt' => 'فاکتور مرجع دیگر ارسال‌شده نیست؛ دریافت انجام نشد.']);
                            }
                        }
                    }
                }
            } elseif (in_array($receipt->source_type, [
                WarehouseInboundReceipt::SOURCE_INVOICE_CANCEL,
                WarehouseInboundReceipt::SOURCE_INVOICE_ADJUSTMENT,
                WarehouseInboundReceipt::SOURCE_FINANCE_ADJUSTMENT_LEGACY,
            ], true)) {
                $sourceInvoice = Invoice::whereKey($receipt->source_id)->lockForUpdate()->firstOrFail();
            }
            $locked = WarehouseInboundReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            $locked->load('items');
            if ($expectedVersion !== null && ! hash_equals(\App\Support\InboundReviewVersion::token($locked), $expectedVersion)) {
                throw ValidationException::withMessages(['receipt' => 'این سند توسط گارانتی یا کاربر دیگری اصلاح شده است؛ صفحه را تازه کنید و آخرین نسخه را بررسی کنید.']);
            }

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'receipt' => 'این رسید قبلاً بررسی شده و امکان ثبت مجدد آن وجود ندارد.',
                ]);
            }

            $items = $locked->items()->with(['product', 'variant', 'suggestedWarehouse'])->lockForUpdate()->get();
            if ($locked->source_meta['controlled_return'] ?? false) {
                $held = $items->filter(fn ($item) => $item->suggestedWarehouse?->type === 'return');
                $heldIds = $held->pluck('id')->all();
                if (collect($submittedItems)->contains(fn ($row) => in_array((int) ($row['id'] ?? 0), $heldIds, true))) {
                    throw ValidationException::withMessages(['items' => 'اقلام مرجوعی همراه سند از سمت سرور تعیین تکلیف می‌شوند.']);
                }
                $hasAcceptedCentral = collect($submittedItems)->contains(fn ($row) => (int) ($row['accepted_quantity'] ?? 0) > 0);
                foreach ($held as $item) {
                    $submittedItems[] = ['id' => $item->id, 'accepted_quantity' => $hasAcceptedCentral ? $item->expected_quantity : 0,
                        'received_warehouse_id' => $item->suggested_warehouse_id,
                        'note' => $hasAcceptedCentral ? null : 'لغو همراه با رد کل دریافت مرکزی'];
                }
            }
            $submitted = collect($submittedItems)->keyBy(fn(array $row) => (int) ($row['id'] ?? 0));

            if (count($submittedItems) !== $submitted->count() || $submitted->count() !== $items->count() || $items->contains(fn($item) => ! $submitted->has((int) $item->id))) {
                throw ValidationException::withMessages([
                    'items' => 'فهرست اقلام رسید تغییر کرده است. صفحه را بروزرسانی و دوباره بررسی کنید.',
                ]);
            }

            $warehouseIds = $submitted->pluck('received_warehouse_id')->map(fn($id) => (int) $id)->unique()->sort()->values();
            $warehouses = Warehouse::query()
                ->whereIn('id', $warehouseIds)
                ->where('is_active', true)
                ->whereIn('type', ['central', 'return'])
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($warehouses->count() !== $warehouseIds->count()) {
                throw ValidationException::withMessages(['items' => 'یکی از انبارهای مقصد نامعتبر یا غیرفعال است.']);
            }

            $normalized = [];
            $hasDiscrepancy = false;
            $hasUnexplainedDiscrepancy = false;
            $reviewAdjustment = $locked->isSalesReviewAdjustment();
            foreach ($items as $item) {
                $row = $submitted->get((int) $item->id);
                if ($reviewAdjustment) {
                    $count = $row['accepted_quantity'] ?? null;
                    if ((!is_int($count) && !is_string($count)) || filter_var($count, FILTER_VALIDATE_INT) === false) {
                        throw ValidationException::withMessages(['items' => 'تعداد واقعی هر قلم را وارد کنید. اگر کالایی تحویل نگرفتید، صفر بنویسید.']);
                    }
                    if ((int) $count > $item->expected_quantity) {
                        throw ValidationException::withMessages(['items' => 'تعداد دریافتی هر قلم نمی‌تواند از تعداد کسرشده در اصلاح فاکتور بیشتر باشد.']);
                    }
                }
                $accepted = (int) ($row['accepted_quantity'] ?? 0);
                if ($accepted < 0) {
                    throw ValidationException::withMessages([
                        'items' => 'تعداد دریافت‌شده نمی‌تواند منفی باشد.',
                    ]);
                }

                $warehouseId = (int) ($row['received_warehouse_id'] ?? 0);
                $warehouse = $warehouses->get($warehouseId);
                if (! $warehouse) {
                    throw ValidationException::withMessages(['items' => 'انبار مقصد انتخاب‌شده معتبر نیست.']);
                }

                $itemNote = trim((string) ($row['note'] ?? '')) ?: null;
                $itemHasDiscrepancy = $accepted !== (int) $item->expected_quantity
                    || $warehouseId !== (int) $item->suggested_warehouse_id;
                if ($itemHasDiscrepancy) {
                    $hasDiscrepancy = true;
                    $hasUnexplainedDiscrepancy = $hasUnexplainedDiscrepancy || ! $itemNote;
                }

                $normalized[(int) $item->id] = [
                    'accepted_quantity' => $accepted,
                    'received_warehouse_id' => $warehouseId,
                    'condition' => ($locked->source_meta['controlled_return'] ?? false)
                        ? ($warehouse->type === 'central' ? SalesReturnDocumentItem::CONDITION_HEALTHY : ($item->condition ?? SalesReturnDocumentItem::CONDITION_HEALTHY))
                        : ($warehouse->type === 'return' ? SalesReturnDocumentItem::CONDITION_DAMAGED : SalesReturnDocumentItem::CONDITION_HEALTHY),
                    'note' => $itemNote,
                ];
            }

            $reviewNote = trim((string) $reviewNote) ?: null;
            if ($hasDiscrepancy && $hasUnexplainedDiscrepancy && ! $reviewNote) {
                throw ValidationException::withMessages([
                    'review_note' => 'برای ثبت دریافت با مغایرت، توضیح مدیر انبار الزامی است.',
                ]);
            }

            foreach ($items as $item) {
                $row = $normalized[(int) $item->id];
                if ($row['accepted_quantity'] > 0) {
                    $freeze->assertProduct((int) $item->product_id, $row['received_warehouse_id']);
                }
            }

            // Do not increase stock from an invoice whose original deduction
            // cannot be verified. Financial-only/zero-quantity operations are unchanged.
            if (collect($normalized)->contains(fn (array $row): bool => (int) $row['accepted_quantity'] > 0)) {
                $sourceInvoice?->assertStockDeducted();
                $salesSourceInvoices->each->assertStockDeducted();
            }

            if ($locked->source_type === WarehouseInboundReceipt::SOURCE_SALES_RETURN) {
                $this->assertSalesReturnQuantitiesAreReturnable($locked, $items, $normalized);
                $this->finalizeSalesReturnFromReceipt($locked, $items, $normalized, $actorId);
                $items->each->refresh();
            }

            $itemsForStock = $items->sortBy(fn($item) => sprintf('%012d:%012d:%012d', (int) $normalized[(int) $item->id]['received_warehouse_id'], (int) $item->product_variant_id, (int) $item->id));
            foreach ($itemsForStock as $item) {
                $row = $normalized[(int) $item->id];
                $accepted = (int) $row['accepted_quantity'];
                $movementId = null;

                if ($accepted > 0) {
                    if ((int) $item->product_id <= 0 || (int) $item->product_variant_id <= 0) {
                        throw ValidationException::withMessages([
                            'items' => 'ارتباط کالا/تنوع یکی از اقلام برای ثبت موجودی معتبر نیست.',
                        ]);
                    }

                    $warehouseId = (int) $row['received_warehouse_id'];
                    $change = new \App\Events\StockChangeRequested(
                        warehouseId: $warehouseId,
                        productId: (int) $item->product_id,
                        variantId: (int) $item->product_variant_id,
                        delta: $accepted,
                        transactionType: self::TRANSACTION_TYPE,
                        reason: $this->movementReason($locked->source_type),
                        referenceType: WarehouseInboundReceiptItem::class,
                        referenceId: (int) $item->id,
                        reference: $locked->receipt_number,
                        actorId: $actorId,
                        note: $this->movementNote($locked, $item),
                    );
                    event($change); // synchronous; exceptions roll back receipt and stock
                    $movementId = (int) $change->movement()->id;
                }

                $item->update([
                    'accepted_quantity' => $accepted,
                    'received_warehouse_id' => $row['received_warehouse_id'],
                    'condition' => $row['condition'],
                    'note' => $row['note'] ?: $item->note,
                    'stock_movement_id' => $movementId,
                ]);
            }

            $acceptedTotal = (int) collect($normalized)->sum('accepted_quantity');
            $locked->update([
                'accepted_quantity' => $acceptedTotal,
                'status' => $hasDiscrepancy
                    ? WarehouseInboundReceipt::STATUS_DISCREPANCY
                    : WarehouseInboundReceipt::STATUS_RECEIVED,
                'reviewed_by' => $actorId,
                'reviewed_at' => now(),
                'review_note' => $reviewNote,
            ]);

            return $locked->fresh(['items.product', 'items.variant', 'items.receivedWarehouse', 'requester', 'reviewer']);
        });
    }

    public function prepareInvoiceCancellationUndo(Invoice $invoice, ?int $actorId, ?string $note = null): ?WarehouseInboundReceipt
    {
        $receipt = WarehouseInboundReceipt::query()
            ->where('source_type', WarehouseInboundReceipt::SOURCE_INVOICE_CANCEL)
            ->where('source_id', $invoice->id)
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if (! $receipt) {
            return null;
        }

        if ($receipt->isFinalized()) {
            throw ValidationException::withMessages([
                'invoice' => 'امکان لغو کنسلی وجود ندارد؛ کالای این فاکتور قبلاً توسط انبار دریافت شده است. ابتدا اصلاح انباری رسمی انجام شود.',
            ]);
        }

        if (!$receipt->isPending() || $receipt->accepted_quantity !== 0 || $receipt->reviewed_at
            || (int) ($receipt->source_meta['customer_id'] ?? 0) !== (int) $invoice->customer_id
            || (int) $receipt->expected_quantity !== (int) $invoice->items->sum('quantity')
            || $receipt->items()->where('accepted_quantity', '>', 0)->exists()) {
            throw ValidationException::withMessages(['invoice' => 'وضعیت دریافت کالای این فاکتور مشخص نیست. ابتدا رسید انبار بررسی شود.']);
        }
        $receipt->update([
            'status' => WarehouseInboundReceipt::STATUS_CANCELLED,
            'cancelled_by' => $actorId,
            'cancelled_at' => now(),
            'review_note' => trim(($receipt->review_note ? $receipt->review_note . "\n" : '') . 'لغو صف به علت لغو کنسلی فاکتور. ' . ($note ?: '')),
        ]);

        return $receipt;
    }

    private function createReceipt(
        string $sourceType,
        int $sourceId,
        string $operationKey,
        string $sourceNumber,
        array $lines,
        ?int $actorId,
        ?string $note,
        array $sourceMeta = []
    ): WarehouseInboundReceipt {
        $lines = collect($lines)->filter(fn(array $line) => (int) ($line['expected_quantity'] ?? 0) > 0)->values();
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'هیچ قلمی برای ورود به صف انبار وجود ندارد.']);
        }

        $receipt = WarehouseInboundReceipt::create([
            'receipt_number' => $this->nextReceiptNumber(),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'operation_key' => $operationKey,
            'source_number_snapshot' => $sourceNumber,
            'customer_name_snapshot' => $sourceMeta['customer_name'] ?? null,
            'source_meta' => $sourceMeta,
            'status' => WarehouseInboundReceipt::STATUS_PENDING,
            'expected_quantity' => (int) $lines->sum('expected_quantity'),
            'accepted_quantity' => 0,
            'requested_by' => $actorId,
            'request_note' => $note,
        ]);

        foreach ($lines as $line) {
            $receipt->items()->create([
                'source_item_type' => $line['source_item_type'] ?? null,
                'source_item_id' => $line['source_item_id'] ?? null,
                'product_id' => $line['product_id'] ?? null,
                'product_variant_id' => $line['product_variant_id'] ?? null,
                'product_name_snapshot' => $line['product_name_snapshot'] ?? null,
                'variant_name_snapshot' => $line['variant_name_snapshot'] ?? null,
                'sku_snapshot' => $line['sku_snapshot'] ?? null,
                'expected_quantity' => (int) $line['expected_quantity'],
                'accepted_quantity' => 0,
                'suggested_warehouse_id' => $line['suggested_warehouse_id'] ?? null,
                'condition' => $line['condition'] ?? null,
                'reason' => $line['reason'] ?? null,
                'source_meta' => $line['source_meta'] ?? null,
                'note' => $line['note'] ?? null,
            ]);
        }

        return $receipt->fresh('items');
    }


    /**
     * نهایی‌سازی برگشت‌هایی که هیچ قلمی برای انبار مرکزی ندارند.
     * این مسیر عمداً موجودی را تغییر نمی‌دهد و فقط اثر مالی/وضعیت سند را اعمال می‌کند.
     */
    public function finalizeSalesReturnWithoutInbound(SalesReturnDocument $document, int $actorId): void
    {
        DB::transaction(function () use ($document, $actorId) {
            $doc = SalesReturnDocument::query()
                ->whereKey($document->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($doc->isApplied()) {
                return;
            }

            $doc->load('items');

            if ($doc->return_flow === SalesReturnDocument::FLOW_PHYSICAL) {
                throw ValidationException::withMessages(['document' => 'برگشت فیزیکی فقط پس از تأیید دریافت انبار نهایی می‌شود.']);
            }
            if ($doc->isFinancialOnly() && mb_strlen(trim((string) $doc->financial_only_reason)) < 3) {
                throw ValidationException::withMessages(['financial_only_reason' => 'دلیل برگشت صرفاً مالی و عدم تحویل کالا را وارد کنید.']);
            }
            if (! $doc->isDraft() && ! $doc->isPendingWarehouse()) {
                throw ValidationException::withMessages(['document' => 'این سند قابل نهایی‌سازی مالی نیست.']);
            }

            if (! $doc->isFinancialOnly() && $doc->items->contains(fn($item) => (int) $item->destination_warehouse_id === (int) WarehouseStockService::centralWarehouseId())) {
                throw ValidationException::withMessages([
                    'document' => 'این سند دارای قلم مقصد انبار مرکزی است و باید از صف ورود موجودی عبور کند.',
                ]);
            }

            if (! $doc->isFinancialOnly()) {
                app(SalesReturnSellingPriceService::class)->finalize($doc, $actorId);
            }

            // A return moved to central and then back to return-only has already
            // reversed its original credit. Keep that history and post a new credit.
            $requeuedReceipt=WarehouseInboundReceipt::where('source_type','sales_return')->where('source_id',$doc->id)->where('operation_key','like','revision-direct-%')->where('status','cancelled')->where('accepted_quantity',0)->latest('id')->first();
            if ((int) $doc->total_refund_amount > 0) {
                CustomerLedger::updateOrCreate(
                    [
                        'customer_id' => $doc->customer_id,
                        'reference_type' => $requeuedReceipt ? self::TRANSACTION_TYPE : SalesReturnDocument::class,
                        'reference_id' => $requeuedReceipt ? $requeuedReceipt->id : $doc->id,
                        'type' => 'credit',
                    ],
                    [
                        'amount' => (int) $doc->total_refund_amount,
                        'note' => 'بستانکاری بابت برگشت از فروش شماره ' . $doc->document_number,
                    ]
                );
            }

            $doc->update([
                'status' => SalesReturnDocument::STATUS_APPLIED,
                'applied_by' => $actorId,
                'applied_at' => now(),
                'updated_by' => $actorId,
            ]);

            $this->commissionReturnOutbox->stage((int) $doc->id, $actorId);
        });
    }

    private function finalizeSalesReturnFromReceipt(
        WarehouseInboundReceipt $receipt,
        $receiptItems,
        array $normalized,
        int $actorId
    ): void {
        $document = SalesReturnDocument::query()
            ->whereKey($receipt->source_id)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $document->isPendingWarehouse()) {
            throw ValidationException::withMessages([
                'receipt' => 'وضعیت سند برگشت از فروش با صف انبار سازگار نیست.',
            ]);
        }

        $documentItems = $document->items()->with(['product', 'variant'])->lockForUpdate()->get()->keyBy('id');
        $acceptedRows = [];
        foreach ($receiptItems as $receiptItem) {
            $sourceItem = $documentItems->get((int) $receiptItem->source_item_id);
            if (! $sourceItem) {
                throw ValidationException::withMessages(['items' => 'یکی از اقلام سند برگشت از فروش تغییر کرده است.']);
            }
            $accepted = (int) $normalized[(int) $receiptItem->id]['accepted_quantity'];
            if ($document->isInternal() && $accepted > 0) {
                $acceptedRows[] = [
                    'invoice_item_id' => $sourceItem->invoice_item_id,
                    'return_item_id' => $sourceItem->id,
                    'destination_warehouse_id' => $sourceItem->destination_warehouse_id,
                    'return_quantity' => $accepted,
                ];
            }
        }

        $previewByInvoiceItem = collect();
        if ($document->isInternal()) {
            $previewByInvoiceItem = $this->salesReturnCalculator->calculateDocumentPreview($document, $acceptedRows)
                ->keyBy(fn(array $row) => (int) ($document->isSimpleWorkflow() ? $row['return_item_id'] : $row['invoice_item']->id));
        }

        foreach ($receiptItems as $receiptItem) {
            $sourceItem = $documentItems->get((int) $receiptItem->source_item_id);
            $row = $normalized[(int) $receiptItem->id];
            $accepted = (int) $row['accepted_quantity'];
            $updates = [
                'return_quantity' => $accepted,
                'destination_warehouse_id' => (int) $row['received_warehouse_id'],
                'item_condition' => $row['condition'],
            ];

            if ($document->isInternal()) {
                $preview = $accepted > 0 ? $previewByInvoiceItem->get((int) ($document->isSimpleWorkflow() ? $sourceItem->id : $sourceItem->invoice_item_id)) : null;
                $updates += [
                    'previously_returned_quantity_snapshot' => (int) ($preview['previous_quantity'] ?? $sourceItem->previously_returned_quantity_snapshot),
                    'allocated_invoice_discount_snapshot' => (int) ($preview['allocated_discount'] ?? $sourceItem->allocated_invoice_discount_snapshot),
                    'refund_unit_price' => (int) ($preview['refund_unit_price'] ?? 0),
                    'refund_amount' => (int) ($preview['refund_amount'] ?? 0),
                ];
            } else {
                $updates['refund_amount'] = $accepted * (int) $sourceItem->refund_unit_price;
            }

            $sourceItem->update($updates);
        }

        $document->load('items');
        $acceptedItems = $document->items->where('return_quantity', '>', 0);
        $totalQuantity = (int) $acceptedItems->sum('return_quantity');
        $totalAmount = (int) $acceptedItems->sum('refund_amount');

        $document->update([
            'items_count' => $acceptedItems->count(),
            'total_quantity' => $totalQuantity,
            'total_refund_amount' => $totalAmount,
            'updated_by' => $actorId,
        ]);

        if ($totalQuantity <= 0) {
            $document->update([
                'status' => SalesReturnDocument::STATUS_CANCELLED,
                'cancelled_by' => $actorId,
                'cancelled_at' => now(),
                'cancel_reason' => 'هیچ کالایی توسط انبار دریافت نشد.',
            ]);
            return;
        }

        app(SalesReturnSellingPriceService::class)->finalize($document, $actorId);

        if ($totalAmount > 0) {
            $ledgerReferenceType = str_starts_with((string) $receipt->operation_key, 'revision-')
                ? self::TRANSACTION_TYPE
                : SalesReturnDocument::class;
            $ledgerReferenceId = $ledgerReferenceType === self::TRANSACTION_TYPE
                ? (int) $receipt->id
                : (int) $document->id;
            CustomerLedger::updateOrCreate(
                [
                    'customer_id' => $document->customer_id,
                    'reference_type' => $ledgerReferenceType,
                    'reference_id' => $ledgerReferenceId,
                    'type' => 'credit',
                ],
                [
                    'amount' => $totalAmount,
                    'note' => 'بستانکاری بابت برگشت از فروش شماره ' . $document->document_number,
                ]
            );
        }

        $document->update([
            'status' => SalesReturnDocument::STATUS_APPLIED,
            'applied_by' => $actorId,
            'applied_at' => now(),
        ]);

        $this->commissionReturnOutbox->stage((int) $document->id, $actorId);
    }

    private function movementReason(string $sourceType): string
    {
        return match ($sourceType) {
            WarehouseInboundReceipt::SOURCE_SALES_RETURN => 'sales_return',
            WarehouseInboundReceipt::SOURCE_INVOICE_CANCEL => 'invoice_cancel_return',
            WarehouseInboundReceipt::SOURCE_INVOICE_ADJUSTMENT,
            WarehouseInboundReceipt::SOURCE_FINANCE_ADJUSTMENT_LEGACY => 'invoice_adjustment_return',
            default => StockMovement::REASON_RETURN,
        };
    }

    private function movementNote(WarehouseInboundReceipt $receipt, WarehouseInboundReceiptItem $item): string
    {
        $source = WarehouseInboundReceipt::sourceLabels()[$receipt->source_type] ?? $receipt->source_type;
        return $source . ' ' . $receipt->source_number_snapshot . ' | رسید ' . $receipt->receipt_number;
    }

    private function nextReceiptNumber(): string
    {
        $now = now();
        DB::table('document_sequences')->insertOrIgnore([
            'type' => 'warehouse_inbound',
            'last_number' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $sequence = DB::table('document_sequences')->where('type', 'warehouse_inbound')->lockForUpdate()->first();
        if (! $sequence) {
            throw new \RuntimeException('Warehouse inbound sequence could not be initialized.');
        }

        $next = (int) $sequence->last_number + 1;
        DB::table('document_sequences')->where('type', 'warehouse_inbound')->update([
            'last_number' => $next,
            'updated_at' => $now,
        ]);

        return 'WI-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private function adjustmentOperationKey(Invoice $invoice, array $lines, string $reason): string
    {
        $canonical = collect($lines)->map(fn(array $line) => [
            'source_item_id' => (int) ($line['source_item_id'] ?? 0),
            'product_id' => (int) ($line['product_id'] ?? 0),
            'variant_id' => (int) ($line['product_variant_id'] ?? 0),
            'quantity' => (int) ($line['expected_quantity'] ?? 0),
            'reason' => (string) ($line['reason'] ?? $reason),
        ])->sortBy(fn(array $line) => implode(':', $line))->values()->all();
        $version = optional($invoice->items_updated_at ?: $invoice->updated_at)->format('Y-m-d H:i:s.u') ?: 'initial';

        return 'adjustment-' . substr(hash('sha256', json_encode([$invoice->id, $version, $reason, $canonical], JSON_UNESCAPED_UNICODE)), 0, 48);
    }

    private function assertSalesReturnQuantitiesAreReturnable(
        WarehouseInboundReceipt $receipt,
        $receiptItems,
        array $normalized
    ): void {
        $document = SalesReturnDocument::query()->whereKey($receipt->source_id)->lockForUpdate()->firstOrFail();
        $documentItems = $document->items()->lockForUpdate()->get()->keyBy('id');

        if ($document->isFinancialOnly()) {
            throw ValidationException::withMessages(['receipt' => 'سند صرفاً مالی نباید رسید دریافت کالا داشته باشد.']);
        }
        $seen = [];
        foreach ($receiptItems as $receiptItem) {
            $sourceItem = $documentItems->get((int) $receiptItem->source_item_id);
            if (! $sourceItem || isset($seen[$sourceItem->id])
                || $receiptItem->source_item_type !== SalesReturnDocumentItem::class
                || (int) $receiptItem->product_id !== (int) $sourceItem->product_id
                || (int) $receiptItem->product_variant_id !== (int) $sourceItem->product_variant_id) {
                throw ValidationException::withMessages(['items' => 'ارتباط قلم رسید با کالا و تنوع سند برگشت معتبر نیست؛ دریافت انجام نشد.']);
            }
            $seen[$sourceItem->id] = true;
            if ($document->isSimpleWorkflow() && (int) $normalized[(int) $receiptItem->id]['accepted_quantity'] > (int) $sourceItem->return_quantity) {
                throw ValidationException::withMessages(['items' => 'تعداد دریافت بیشتر از تعداد درخواست برگشت مجاز نیست.']);
            }
        }
        if (in_array($document->return_flow, [SalesReturnDocument::FLOW_PHYSICAL, SalesReturnDocument::FLOW_CONTROLLED], true)
            && $documentItems->where('return_quantity', '>', 0)->contains(fn ($item) => ! isset($seen[$item->id]))) {
            throw ValidationException::withMessages(['items' => 'رسید تمام اقلام برگشت فیزیکی را پوشش نمی‌دهد؛ ابتدا صف بررسی شود.']);
        }

        if ($document->isInternal()) {
            if ($document->isSimpleWorkflow()) {
                $rows = [];
                foreach ($receiptItems as $receiptItem) {
                    $sourceItem = $documentItems->get((int) $receiptItem->source_item_id);
                    $accepted = (int) $normalized[(int) $receiptItem->id]['accepted_quantity'];
                    if ($accepted > 0) $rows[] = ['invoice_item_id' => $sourceItem->invoice_item_id, 'return_item_id' => $sourceItem->id, 'destination_warehouse_id' => $sourceItem->destination_warehouse_id, 'return_quantity' => $accepted];
                }
                $this->salesReturnCalculator->calculateDocumentPreview($document, $rows);
                return;
            }
            $invoice = Invoice::query()->whereKey($document->invoice_id)->lockForUpdate()->firstOrFail();
            $invoiceItems = $invoice->items()->lockForUpdate()->get()->keyBy('id');
            $previous = $this->salesReturnCalculator->previouslyReturnedQuantities(
                $invoiceItems->keys()->all(),
                (int) $document->id
            );

            foreach ($receiptItems as $receiptItem) {
                $sourceItem = $documentItems->get((int) $receiptItem->source_item_id);
                $invoiceItem = $sourceItem ? $invoiceItems->get((int) $sourceItem->invoice_item_id) : null;
                if (! $sourceItem || ! $invoiceItem) {
                    throw ValidationException::withMessages(['items' => 'ارتباط یکی از اقلام برگشت با فاکتور مبدا معتبر نیست.']);
                }
                $returnable = max((int) $invoiceItem->quantity - (int) ($previous[$invoiceItem->id] ?? 0), 0);
                $accepted = (int) $normalized[(int) $receiptItem->id]['accepted_quantity'];
                if ($accepted > $returnable) {
                    throw ValidationException::withMessages([
                        'items' => "تعداد تأییدشده برای «{$receiptItem->product_name_snapshot}» بیشتر از مقدار واقعی قابل برگشت مشتری است. حداکثر مجاز: {$returnable}",
                    ]);
                }
            }

            return;
        }

        foreach ($receiptItems as $receiptItem) {
            $sourceItem = $documentItems->get((int) $receiptItem->source_item_id);
            $sold = (int) ($sourceItem?->sold_quantity_snapshot ?? 0);
            $accepted = (int) $normalized[(int) $receiptItem->id]['accepted_quantity'];
            if ($sold > 0 && $accepted > $sold) {
                throw ValidationException::withMessages([
                    'items' => "تعداد تأییدشده برای «{$receiptItem->product_name_snapshot}» از تعداد فروخته‌شده بیشتر است. حداکثر مجاز: {$sold}",
                ]);
            }
        }
    }
}
