<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PreinvoiceOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\SalesReturnDocument;
use App\Models\WarehouseStock;
use App\Support\DocumentCodeGenerator;
use App\Support\ActivityLogger;
use App\Support\SalesDocumentTotals;
use App\Services\Sales\SalePriceGuard;
use App\Services\SalesWorkflow\CustomerCashCredit;
use App\Services\SalesWorkflow\DispatchReview;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

class SalesHavalehService
{
    public function __construct(
        private readonly SalesHavalehStatusService $statusService,
        private readonly InventoryService $inventoryService,
        private readonly CustomerLedgerService $ledgerService,
        private readonly SalesHavalehHistoryService $historyService,
        private readonly CentralInventoryService $centralInventoryService,
        private readonly SalesDocumentAccessService $accessService,
        private readonly SalePriceGuard $salePriceGuard,
        private readonly WarehouseInboundService $warehouseInbound,
        private readonly InvoiceReapprovalRevisionRecorder $revisionRecorder,
        private readonly InvoiceSalesQuota $quota,
    ) {}

    public function updateItemsForInvoice(
        Invoice $invoice,
        array $items,
        int $userId,
        ?string $changeReason = null,
        ?string $changeNote = null
    ): Invoice {
        $changeReason = trim((string) $changeReason);
        $changeNote = $changeNote !== null ? trim((string) $changeNote) : null;

        return DB::transaction(function () use ($invoice, $items, $userId, $changeReason, $changeNote) {
            $rule = $this->quota->lockRule();
            $user = auth()->user();
            if (! $this->canEditSalesHavalehItems($invoice, $user)) {
                abort(403, 'فقط فروشنده ثبت‌کننده سند، مدیر یا انبار مجاز به ویرایش اقلام است.');
            }

            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $invoice->assertFinanciallyMutable();
            abort_if($invoice->hasApprovedSalesTerms(), 409, 'اصلاح این فاکتور فقط از صف جمع‌آوری و با تأیید مالی انجام می‌شود.');
            $invoice->assertStockDeducted();
            $lockedItems = $invoice->items()->with(['product', 'variant'])->lockForUpdate()->get();
            $beforeItems = $lockedItems->map(fn (InvoiceItem $item) => clone $item);
            $invoice->setRelation('items', $lockedItems);
            $itemsById = $lockedItems->keyBy('id');
            $pendingInboundLines = [];
            $centralWarehouseId = WarehouseStockService::centralWarehouseId();

            $hasChanges = $this->itemsActuallyChanged($invoice, $items);
            if (! $hasChanges) {
                throw ValidationException::withMessages([
                    'items' => 'هیچ تغییری برای ثبت در حواله فروش پیدا نشد.',
                ]);
            }
            if (blank($changeReason)) {
                throw ValidationException::withMessages([
                    'change_reason' => 'برای حذف، اضافه یا ویرایش اقلام حواله فروش، انتخاب دلیل الزامی است.',
                ]);
            }

            [$old, $desired] = $this->requestedQuantities($invoice, $items);
            $this->quota->check($rule, $invoice, $old, collect($desired));
            $this->validateRequestedStockAvailability($old, $desired);

            $requestedIds = collect($items)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

            foreach ($invoice->items as $item) {
                if (!in_array((int) $item->id, $requestedIds, true)) {
                    $pendingInboundLines[] = $this->warehouseInbound->invoiceItemLine(
                        $item,
                        (int) $item->quantity,
                        $centralWarehouseId,
                        'حذف آیتم حواله فروش',
                        $changeReason === 'physical_shortage' ? 'physical_shortage' : 'item_removed'
                    );

                    $this->historyService->log($invoice, 'item_removed', 'items', (string) $item->id, null, $this->itemChangeDescription('آیتم ' . $this->itemLabel($item) . ' حذف شد؛ ' . number_format((int) $item->quantity) . ' عدد به صف دریافت انبار ارسال شد.', $changeReason, $changeNote), $userId);
                    $this->logItemStockAudit($invoice, $item, (int) $item->quantity, 0, $changeReason, $changeNote, $userId);
                    $item->delete();
                }
            }

            foreach ($items as $row) {
                $itemId = (int) ($row['id'] ?? 0);
                if ($itemId <= 0) {
                    $this->addInvoiceItem($invoice, $row, $changeReason, $changeNote, $userId);
                    continue;
                }

                $newQty = (int) $row['quantity'];
                $newPrice = (int) $row['price'];

                $item = $itemsById->get($itemId);
                if (!$item) {
                    continue;
                }
                if ($newQty > 0) {
                    $this->salePriceGuard->assertInvoiceUnitPrice($newPrice, 'items');
                }

                $oldQty = (int) $item->quantity;
                $oldPrice = (int) $item->price;

                if ($newQty <= 0) {
                    $pendingInboundLines[] = $this->warehouseInbound->invoiceItemLine(
                        $item,
                        $oldQty,
                        $centralWarehouseId,
                        'حذف آیتم حواله فروش',
                        $changeReason === 'physical_shortage' ? 'physical_shortage' : 'item_removed'
                    );
                    $this->historyService->log($invoice, 'item_removed', 'items', (string) $item->id, null, $this->itemChangeDescription('آیتم ' . $this->itemLabel($item) . ' حذف شد؛ ' . number_format($oldQty) . ' عدد به صف دریافت انبار ارسال شد.', $changeReason, $changeNote), $userId);
                    $this->logItemStockAudit($invoice, $item, $oldQty, 0, $changeReason, $changeNote, $userId);
                    $item->delete();

                    continue;
                }

                $delta = $newQty - $oldQty;

                if ($delta > 0) {
                    $this->assertItemStockAvailable((int) $item->product_id, (int) $item->variant_id, $delta, $item->source_warehouse_id);
                    $this->adjustSaleItemStock($invoice, $item, -$delta, StockMovement::REASON_SALE, 'کسر موجودی بابت افزایش تعداد آیتم حواله فروش', $changeReason, $changeNote);
                    $this->historyService->log($invoice, 'item_quantity_increased', 'quantity', (string) $oldQty, (string) $newQty, $this->itemChangeDescription('تعداد آیتم ' . $this->itemLabel($item) . ' از ' . number_format($oldQty) . ' به ' . number_format($newQty) . ' تغییر کرد؛ ' . number_format($delta) . ' عدد از موجودی مرکزی کم شد.', $changeReason, $changeNote), $userId);
                    $this->logItemStockAudit($invoice, $item, $oldQty, $newQty, $changeReason, $changeNote, $userId);
                } elseif ($delta < 0) {
                    $pendingInboundLines[] = $this->warehouseInbound->invoiceItemLine(
                        $item,
                        abs($delta),
                        $centralWarehouseId,
                        'کاهش تعداد آیتم حواله فروش',
                        $changeReason === 'physical_shortage' ? 'physical_shortage' : 'quantity_decreased',
                        ['old_quantity' => $oldQty, 'new_quantity' => $newQty]
                    );
                    $this->historyService->log($invoice, 'item_quantity_decreased', 'quantity', (string) $oldQty, (string) $newQty, $this->itemChangeDescription('تعداد آیتم ' . $this->itemLabel($item) . ' از ' . number_format($oldQty) . ' به ' . number_format($newQty) . ' تغییر کرد؛ ' . number_format(abs($delta)) . ' عدد به صف دریافت انبار ارسال شد.', $changeReason, $changeNote), $userId);
                    $this->logItemStockAudit($invoice, $item, $oldQty, $newQty, $changeReason, $changeNote, $userId);
                }

                if ($oldPrice !== $newPrice) {
                    $this->historyService->log($invoice, 'item_price_changed', 'price', (string) $oldPrice, (string) $newPrice, $this->itemChangeDescription('قیمت آیتم ' . $this->itemLabel($item) . ' از ' . number_format($oldPrice) . ' به ' . number_format($newPrice) . ' تغییر کرد.', $changeReason, $changeNote), $userId);
                }

                $lineDiscount = SalesDocumentTotals::proportionalLineDiscount($oldQty, (int) ($item->line_discount_amount ?? 0), $newQty, $newPrice);
                $lineTotal = max(($newQty * $newPrice) - $lineDiscount, 0);
                $item->update([
                    'quantity' => $newQty,
                    'price' => $newPrice,
                    'line_discount_amount' => $lineDiscount,
                    'line_total' => $lineTotal,
                ]);
            }

            $invoice->refresh()->load(['items', 'preinvoiceOrder']);
            $snapshot = $this->invoiceSnapshotPayload($invoice, (int) $invoice->discount_amount, (int) $invoice->shipping_price);
            $newTotal = (int) $snapshot['total'];
            $oldTotal = (int) $invoice->total;

            $invoice->update($snapshot + [
                'status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL,
                'status_changed_at' => now(),
                'status_changed_by' => $userId,
                'items_updated_at' => now(),
                'items_updated_by' => $userId,
            ]);

            $this->revisionRecorder->record(
                $invoice,
                $beforeItems,
                $invoice->items()->with(['product', 'variant'])->get(),
                $oldTotal,
                $newTotal,
                $changeReason,
                $changeNote,
                $userId,
            );



            if ($oldTotal !== $newTotal) {
                $this->historyService->log($invoice, 'amount_recalculated', 'total', (string) $oldTotal, (string) $newTotal, 'بروزرسانی مبلغ کل حواله فروش', $userId);
            }

            $this->syncLinkedPreinvoiceForFinanceReapproval($invoice->fresh(['items', 'preinvoiceOrder.items']), $userId, $changeReason, $changeNote, $oldTotal, $newTotal);
            $this->warehouseInbound->queueInvoiceAdjustment(
                $invoice->fresh(),
                $pendingInboundLines,
                $userId,
                $changeReason ?: 'invoice_correction'
            );

            return $invoice->fresh(['items.product', 'items.variant', 'preinvoiceOrder']);
        });
    }



    public function updateInvoiceByFinance(
        Invoice $invoice,
        array $header,
        array $items,
        int $userId,
        string $editReason
    ): Invoice {
        $editReason = trim($editReason);

        return DB::transaction(function () use ($invoice, $header, $items, $userId, $editReason) {
            if ($editReason === '') {
                throw ValidationException::withMessages(['edit_reason' => 'ثبت یادداشت ویرایش فاکتور برای مالی الزامی است.']);
            }

            $rule = $this->quota->lockRule();
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $invoice->assertFinanciallyMutable();
            $invoice->assertStockDeducted();
            $lockedItems = $invoice->items()->with(['product', 'variant'])->lockForUpdate()->get();
            $invoice->setRelation('items', $lockedItems);
            if ($rule) {
                [$old, $desired] = $this->requestedQuantities($invoice, $items, replaceVariants: true);
                $this->quota->check($rule, $invoice, $old, collect($desired));
            }
            $itemsById = $lockedItems->keyBy('id');
            $oldTotal = (int) $invoice->total;
            $pendingInboundLines = [];
            $centralWarehouseId = WarehouseStockService::centralWarehouseId();

            $requestedIds = collect($items)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
            foreach ($lockedItems as $item) {
                if (! in_array((int) $item->id, $requestedIds, true)) {
                    $pendingInboundLines[] = $this->warehouseInbound->invoiceItemLine(
                        $item,
                        (int) $item->quantity,
                        $centralWarehouseId,
                        'حذف ردیف توسط مالی',
                        'item_removed'
                    );
                    $this->historyService->log($invoice, 'finance_item_removed', 'items', (string) $item->id, null, $this->itemChangeDescription('ردیف ' . $this->itemLabel($item) . ' توسط مالی حذف شد و کالای آن برای دریافت به صف انبار ارسال شد.', 'finance_correction', $editReason), $userId);
                    $item->delete();
                }
            }

            foreach (array_values($items) as $index => $row) {
                $itemId = (int) ($row['id'] ?? 0);
                if ($itemId <= 0) {
                    $this->addInvoiceItem($invoice, array_merge($row, ['sort_order' => $index + 1]), 'finance_correction', $editReason, $userId);
                    continue;
                }

                $item = $itemsById->get($itemId);
                if (! $item) {
                    continue;
                }

                $newQty = (int) ($row['quantity'] ?? 0);
                $newPrice = (int) ($row['price'] ?? 0);
                $newDiscount = max(0, (int) ($row['line_discount_amount'] ?? 0));
                $newVariantId = (int) ($row['variant_id'] ?? $item->variant_id);
                $newProductId = (int) ($row['product_id'] ?? $item->product_id);

                if ($newQty > 0) {
                    $this->salePriceGuard->assertInvoiceUnitPrice($newPrice, 'items');
                }

                if ($newQty <= 0) {
                    $pendingInboundLines[] = $this->warehouseInbound->invoiceItemLine(
                        $item,
                        (int) $item->quantity,
                        $centralWarehouseId,
                        'حذف ردیف توسط مالی',
                        'item_removed'
                    );
                    $this->historyService->log($invoice, 'finance_item_removed', 'items', (string) $item->id, null, $this->itemChangeDescription('ردیف ' . $this->itemLabel($item) . ' توسط مالی حذف شد و کالای آن برای دریافت به صف انبار ارسال شد.', 'finance_correction', $editReason), $userId);
                    $item->delete();
                    continue;
                }

                if ($newVariantId !== (int) $item->variant_id || $newProductId !== (int) $item->product_id) {
                    $variant = ProductVariant::query()->with('product')->whereKey($newVariantId)->where('product_id', $newProductId)->lockForUpdate()->firstOrFail();
                    $this->assertItemStockAvailable($newProductId, $newVariantId, $newQty, $item->source_warehouse_id);
                    $pendingInboundLines[] = $this->warehouseInbound->invoiceItemLine(
                        $item,
                        (int) $item->quantity,
                        $centralWarehouseId,
                        'برگشت کالای قبلی بابت تغییر تنوع توسط مالی',
                        'variant_changed',
                        ['new_product_id' => $newProductId, 'new_variant_id' => $newVariantId]
                    );
                    $item->forceFill(['product_id' => (int) $variant->product_id, 'variant_id' => $newVariantId]);
                    $this->adjustSaleItemStock($invoice, $item, -$newQty, StockMovement::REASON_SALE, 'کسر موجودی کالای جدید بابت تغییر تنوع توسط مالی', 'finance_correction', $editReason);
                } else {
                    $delta = $newQty - (int) $item->quantity;
                    if ($delta > 0) {
                        $this->assertItemStockAvailable((int) $item->product_id, (int) $item->variant_id, $delta, $item->source_warehouse_id);
                        $this->adjustSaleItemStock($invoice, $item, -$delta, StockMovement::REASON_SALE, 'کسر موجودی بابت افزایش تعداد توسط مالی', 'finance_correction', $editReason);
                    } elseif ($delta < 0) {
                        $pendingInboundLines[] = $this->warehouseInbound->invoiceItemLine(
                            $item,
                            abs($delta),
                            $centralWarehouseId,
                            'برگشت موجودی بابت کاهش تعداد توسط مالی',
                            'quantity_decreased',
                            ['old_quantity' => (int) $item->quantity, 'new_quantity' => $newQty]
                        );
                    }
                }

                $lineDiscount = min($newDiscount, $newQty * $newPrice);
                $item->update([
                    'quantity' => $newQty,
                    'price' => $newPrice,
                    'line_discount_amount' => $lineDiscount,
                    'line_total' => max(($newQty * $newPrice) - $lineDiscount, 0),
                    'sort_order' => $index + 1,
                ]);
            }

            $invoice->refresh()->load(['items', 'preinvoiceOrder.items']);
            $snapshot = $this->invoiceSnapshotPayload($invoice, (int) ($header['discount_amount'] ?? 0), (int) ($header['shipping_price'] ?? 0));
            $invoice->update($snapshot + [
                'items_updated_at' => now(),
                'items_updated_by' => $userId,
            ]);

            $this->ledgerService->syncInvoiceDebit($invoice->fresh());
            $this->syncLinkedPreinvoiceValues($invoice->fresh(['items', 'preinvoiceOrder.items']), $userId);
            $this->warehouseInbound->queueInvoiceAdjustment($invoice->fresh(), $pendingInboundLines, $userId, $editReason);
            $this->historyService->log($invoice->fresh(), 'finance_invoice_edited', 'total', (string) $oldTotal, (string) $invoice->fresh()->total, 'ویرایش کامل فاکتور توسط مالی: ' . $editReason, $userId);
            ActivityLogger::log('finance_invoice_edited', $invoice->fresh(), 'فاکتور توسط مالی ویرایش شد.', ['reason' => $editReason, 'old_total' => $oldTotal, 'new_total' => (int) $invoice->fresh()->total, 'warehouse_inbound_queued' => count($pendingInboundLines)]);

            return $invoice->fresh(['items.product', 'items.variant', 'preinvoiceOrder']);
        });
    }


    private function invoiceSnapshotPayload(Invoice $invoice, int $documentDiscount, int $shippingPrice, ?string $allocationMode = null): array
    {
        $allocationMode = (string) ($allocationMode ?? $invoice->discount_allocation_mode ?? '');
        $totals = SalesDocumentTotals::calculate($invoice->items, $documentDiscount, $shippingPrice, ['discount_allocation_mode' => $allocationMode]);

        return [
            'discount_amount' => $documentDiscount,
            'shipping_price' => $shippingPrice,
            'subtotal' => (int) $totals['subtotal_before_discount'],
            'total' => (int) $totals['grand_total'],
            'invoice_discount_amount' => (int) $totals['invoice_discount'],
            'product_discount_amount' => (int) $totals['items_discount'],
            'discount_allocation_mode' => $allocationMode,
        ];
    }

    private function syncLinkedPreinvoiceValues(Invoice $invoice, int $userId): void
    {
        $order = $invoice->preinvoiceOrder()->lockForUpdate()->first();
        if (! $order) return;
        $order->items()->delete();
        foreach ($invoice->items as $item) {
            $order->items()->create([
                'product_id' => (int) $item->product_id,
                'variant_id' => (int) $item->variant_id,
                'source_warehouse_id' => $item->source_warehouse_id,
                'quantity' => (int) $item->quantity,
                'price' => (int) $item->price,
                'line_total' => (int) $item->line_total,
                'sort_order' => (int) ($item->sort_order ?: 0),
                'line_discount_amount' => (int) ($item->line_discount_amount ?? 0),
            ]);
        }
        $order->update([
            'customer_name' => $invoice->customer_name,
            'customer_mobile' => $invoice->customer_mobile,
            'customer_address' => $invoice->customer_address,
            'discount_amount' => (int) $invoice->discount_amount,
            'shipping_price' => (int) $invoice->shipping_price,
            'total_price' => (int) $invoice->total,
            'items_updated_at' => now(),
            'items_updated_by' => $userId,
        ]);
    }




    public function updateItems(
        Invoice $invoice,
        array $items,
        int $userId,
        ?string $changeReason = null,
        ?string $changeNote = null
    ): Invoice {
        return $this->updateItemsForInvoice($invoice, $items, $userId, (string) $changeReason, $changeNote);
    }


    private function syncLinkedPreinvoiceForFinanceReapproval(Invoice $invoice, int $userId, ?string $reason, ?string $note, int $oldTotal, int $newTotal): void
    {
        $order = $invoice->preinvoiceOrder()->lockForUpdate()->first();
        if (! $order) {
            return;
        }

        $oldStatus = (string) $order->status;
        $order->items()->delete();
        foreach ($invoice->items as $item) {
            $order->items()->create([
                'product_id' => (int) $item->product_id,
                'variant_id' => (int) $item->variant_id,
                'source_warehouse_id' => $item->source_warehouse_id,
                'quantity' => (int) $item->quantity,
                'price' => (int) $item->price,
                'line_total' => max(((int) $item->quantity * (int) $item->price) - (int) ($item->line_discount_amount ?? 0), 0),
                'sort_order' => (int) ($item->sort_order ?: 0),
                'line_discount_amount' => (int) ($item->line_discount_amount ?? 0),
            ]);
        }

        $order->update([
            'customer_id' => $invoice->customer_id,
            'customer_name' => $invoice->customer_name,
            'customer_mobile' => $invoice->customer_mobile,
            'customer_address' => $invoice->customer_address,
            'province_id' => $invoice->province_id,
            'city_id' => $invoice->city_id,
            'shipping_id' => $invoice->shipping_id,
            'shipping_price' => (int) $invoice->shipping_price,
            'discount_amount' => (int) $invoice->discount_amount,
            'total_price' => (int) $invoice->total,
            'status' => PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE,
            'stock_frozen_until' => null,
            'stock_released_at' => null,
            'items_updated_at' => now(),
            'items_updated_by' => $userId,
        ]);

        $this->historyService->log($invoice, 'sent_to_finance_reapproval', 'status', null, Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, 'ویرایش اقلام توسط انبار ثبت شد و سند با همان شماره برای تایید مالی مجدد ارسال شد.', $userId);
        ActivityLogger::log('invoice_warehouse_edit_finance_reapproval', $invoice->fresh(), 'فاکتور توسط انبار ویرایش و برای تایید مالی مجدد ارسال شد.', [
            'preinvoice_order_id' => $order->id,
            'old_preinvoice_status' => $oldStatus,
            'new_preinvoice_status' => PreinvoiceOrder::STATUS_WAREHOUSE_APPROVED_WAITING_FINANCE,
            'old_total' => $oldTotal,
            'new_total' => $newTotal,
            'reason' => $reason,
            'note' => $note,
        ]);
    }

    private function itemsActuallyChanged(Invoice $invoice, array $items): bool
    {
        $itemsById = $invoice->items->keyBy('id');
        $requestedIds = collect($items)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

        foreach ($invoice->items as $item) {
            if (! in_array((int) $item->id, $requestedIds, true)) {
                return true;
            }
        }

        foreach ($items as $row) {
            $itemId = (int) ($row['id'] ?? 0);
            $newQty = (int) ($row['quantity'] ?? 0);
            $newPrice = (int) ($row['price'] ?? 0);
            $newDiscount = (int) ($row['line_discount_amount'] ?? 0);
            $newVariantId = (int) ($row['variant_id'] ?? 0);

            if ($itemId <= 0) {
                if ($newQty > 0 && (int) ($row['variant_id'] ?? 0) > 0) {
                    return true;
                }
                continue;
            }

            $item = $itemsById->get($itemId);
            if (! $item) {
                continue;
            }

            if ($newQty !== (int) $item->quantity || $newPrice !== (int) $item->price || $newDiscount !== (int) ($item->line_discount_amount ?? 0) || ($newVariantId > 0 && $newVariantId !== (int) $item->variant_id)) {
                return true;
            }
        }

        return false;
    }


    private function requestedQuantities(Invoice $invoice, array $items, bool $replaceVariants = false): array
    {
        $byId = $invoice->items->keyBy('id');
        $old = $invoice->items->groupBy(fn($line)=>$line->variant_id.':'.((int)($line->source_warehouse_id ?? 0)))
            ->map(fn($lines)=>(int)$lines->sum('quantity'));
        $desired = [];
        foreach ($items as $row) {
            $existing = $byId->get((int)($row['id'] ?? 0));
            // Only the finance editor can replace a variant on an existing row.
            $variant = $existing && !$replaceVariants ? (int) $existing->variant_id
                : (int) ($row['variant_id'] ?? $existing?->variant_id ?? 0);
            $source = $existing?->source_warehouse_id;
            $key = $variant.':'.((int)($source ?? 0));
            $desired[$key] = ($desired[$key] ?? 0) + max(0,(int)($row['quantity'] ?? 0));
        }
        ksort($desired);
        return [$old, $desired];
    }

    private function validateRequestedStockAvailability(\Illuminate\Support\Collection $old, array $desired): void
    {
        foreach ($desired as $key=>$quantity) {
            $delta = $quantity-(int)($old[$key] ?? 0);
            if ($delta <= 0) continue;
            [$variantId,$source] = array_map('intval',explode(':',$key));
            $variant = ProductVariant::whereKey($variantId)->lockForUpdate()->firstOrFail();
            $this->assertItemStockAvailable((int)$variant->product_id,$variantId,$delta,$source ?: null);
        }
    }

    private function addInvoiceItem(Invoice $invoice, array $row, ?string $reason, ?string $note, ?int $userId): void
    {
        $variantId = (int) ($row['variant_id'] ?? 0);
        $quantity = (int) ($row['quantity'] ?? 0);
        $price = (int) ($row['price'] ?? 0);

        if ($quantity <= 0) {
            return;
        }
        if ($variantId <= 0) {
            abort(422, 'برای اضافه کردن کالا، انتخاب تنوع کالا الزامی است.');
        }

        $variant = ProductVariant::query()->with('product')->whereKey($variantId)->lockForUpdate()->firstOrFail();
        $this->salePriceGuard->assertInvoiceUnitPrice($price, 'items');
        if (! $variant->is_active) {
            abort(422, 'تنوع کالای انتخاب‌شده فعال نیست.');
        }
        if ($variant->product && $variant->product->is_sellable === false) {
            abort(422, 'کالای انتخاب‌شده قابل فروش نیست.');
        }



        $existingItem = InvoiceItem::query()
            ->where('invoice_id', $invoice->id)
            ->where('product_id', (int) $variant->product_id)
            ->where('variant_id', $variantId)
            ->lockForUpdate()
            ->first();

        $this->assertItemStockAvailable((int) $variant->product_id, $variantId, $quantity, $existingItem?->source_warehouse_id);
        if ($existingItem) {
            $existingItem->loadMissing(['product', 'variant']);
            $oldQty = (int) $existingItem->quantity;
            $oldPrice = (int) $existingItem->price;
            $newQty = $oldQty + $quantity;

            $this->adjustSaleItemStock($invoice, $existingItem, -$quantity, StockMovement::REASON_SALE, 'کسر موجودی بابت افزودن تعداد به آیتم موجود حواله فروش', $reason, $note);

            if ($oldPrice !== $price) {
                $this->historyService->log($invoice, 'item_price_changed', 'price', (string) $oldPrice, (string) $price, $this->itemChangeDescription('قیمت آیتم ' . $this->itemLabel($existingItem) . ' از ' . number_format($oldPrice) . ' به ' . number_format($price) . ' تغییر کرد.', $reason, $note), $userId);
            }

            $lineDiscount = SalesDocumentTotals::proportionalLineDiscount($oldQty, (int) ($existingItem->line_discount_amount ?? 0), $newQty, $price);
            $existingItem->update([
                'quantity' => $newQty,
                'price' => $price,
                'line_discount_amount' => $lineDiscount,
                'line_total' => max(($newQty * $price) - $lineDiscount, 0),
            ]);

            $this->historyService->log($invoice, 'item_quantity_increased', 'quantity', (string) $oldQty, (string) $newQty, $this->itemChangeDescription('آیتم ' . $this->itemLabel($existingItem) . ' قبلاً در حواله وجود داشت؛ تعداد از ' . number_format($oldQty) . ' به ' . number_format($newQty) . ' افزایش یافت و ' . number_format($quantity) . ' عدد از موجودی مرکزی کم شد.', $reason, $note), $userId);
            $this->logItemStockAudit($invoice, $existingItem, $oldQty, $newQty, $reason, $note, $userId);

            return;
        }

        $nextSortOrder = $this->nextInvoiceItemSortOrder($invoice);

        $item = InvoiceItem::query()->create([
            'invoice_id' => $invoice->id,
            'product_id' => (int) $variant->product_id,
            'product_name_snapshot' => $variant->product?->name,
            'variant_id' => $variantId,
            'variant_name_snapshot' => $variant->variant_name,
            'variant_code_snapshot' => $variant->variant_code,
            'quantity' => $quantity,
            'price' => $price,
            'line_total' => max(($quantity * $price) - (int) ($row['line_discount_amount'] ?? 0), 0),
            'sort_order' => (int) ($row['sort_order'] ?? $nextSortOrder),
            'line_discount_amount' => min((int) ($row['line_discount_amount'] ?? 0), $quantity * $price),
        ]);

        $this->adjustSaleItemStock($invoice, $item, -$quantity, StockMovement::REASON_SALE, 'کسر موجودی بابت افزودن آیتم جدید به حواله فروش', $reason, $note);
        $this->historyService->log($invoice, 'item_added', 'items', null, (string) $item->id, $this->itemChangeDescription('آیتم ' . $this->itemLabel($item) . ' اضافه شد؛ ' . number_format($quantity) . ' عدد از موجودی مرکزی کم شد.', $reason, $note), $userId);
        $this->logItemStockAudit($invoice, $item, 0, $quantity, $reason, $note, $userId);
    }


    private function nextInvoiceItemSortOrder(Invoice $invoice): int
    {
        $maxSortOrder = InvoiceItem::query()
            ->where('invoice_id', $invoice->id)
            ->selectRaw('MAX(COALESCE(sort_order, id)) as max_order')
            ->value('max_order');

        return ((int) $maxSortOrder) + 1;
    }

    private function itemLabel(InvoiceItem $item): string
    {
        return trim(($item->product?->name ?: ('#' . $item->product_id)) . ' ' . ($item->variant?->variant_name ? ('/ ' . $item->variant->variant_name) : ''));
    }

    private function itemChangeDescription(string $prefix, ?string $reason, ?string $note): string
    {
        $description = $prefix;
        if ($reason) {
            $description .= ' دلیل: ' . $this->reasonLabel($reason) . '.';
        }
        if ($note) {
            $description .= ' توضیح: ' . $note;
        }

        return $description;
    }

    private function reasonLabel(string $reason): string
    {
        return [
            'price_correction' => 'اصلاح قیمت برای همین فاکتور',
            'customer_quantity_change' => 'تغییر تعداد به درخواست مشتری',
            'item_removed' => 'حذف کالا از فاکتور',
            'item_added' => 'افزودن کالا به فاکتور',
            'physical_shortage' => 'کسری فیزیکی / کالا در انبار پیدا نشد',
            'customer_cancelled' => 'انصراف مشتری',
            'wrong_item' => 'کالای اشتباه',
            'warehouse_correction' => 'اصلاح انبار',
            'finance_correction' => 'اصلاح مالی',
            'replacement' => 'جایگزینی کالا',
            'other' => 'سایر',
        ][$reason] ?? $reason;
    }

    private function canEditSalesHavalehItems(Invoice $invoice, $user): bool
    {
        if (! $user) {
            return false;
        }
        if (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['admin', 'Admin', 'warehouse', 'Warehouse', 'manager', 'Manager'])) {
            return true;
        }

        return $this->accessService->canSellerEditInvoiceItems($invoice, $user);
    }

    private function logItemStockAudit(Invoice $invoice, InvoiceItem $item, int $oldQty, int $newQty, ?string $reason, ?string $note, ?int $userId): void
    {
        $delta = $newQty - $oldQty;
        $this->historyService->log(
            $invoice,
            $newQty <= 0 ? 'item_removed_stock_adjusted' : ($delta > 0 ? 'item_quantity_increased_stock_adjusted' : 'item_quantity_decreased_stock_adjusted'),
            'quantity',
            (string) $oldQty,
            (string) $newQty,
            $delta < 0
                ? 'کالای کسرشده از فاکتور بدون افزایش موجودی، برای بررسی فیزیکی به صف دریافت انبار ارسال شد.'
                : 'ثبت audit تغییر تعداد/حذف آیتم فروش و اصلاح موجودی متناظر.',
            $userId,
            [
                'invoice_item_id' => $item->id,
                'product_id' => $item->product_id,
                'variant_id' => $item->variant_id,
                'old_quantity' => $oldQty,
                'new_quantity' => $newQty,
                'delta' => $delta,
                'returned_to_stock_quantity' => $delta < 0 ? abs($delta) : ($newQty <= 0 ? $oldQty : 0),
                'consumed_from_stock_quantity' => $delta > 0 ? $delta : 0,
                'reason' => $reason ?: 'other',
                'note' => $note,
            ]
        );
    }

    private function adjustSaleItemStock(Invoice $invoice, InvoiceItem $item, int $quantityDelta, string $movementReason, string $message, ?string $reason, ?string $note, ?string $transactionType = null): void
    {
        if ($quantityDelta === 0) {
            return;
        }

        if ((int) $item->variant_id <= 0) {
            abort(422, 'برگشت یا کسر موجودی آیتم فروش بدون تنوع کالا مجاز نیست.');
        }

        $businessReason = $reason ?: 'other';
        $noteText = trim($message . ($businessReason ? ' | دلیل: ' . $businessReason : '') . ($note ? ' | توضیح: ' . $note : ''));

        $this->inventoryService->adjustCentralStock(
            (int) $item->product_id,
            (int) $item->variant_id,
            $quantityDelta,
            $invoice->uuid,
            $noteText,
            [
                'reason' => $movementReason,
                'transaction_type' => $transactionType ?: StockMovement::TRANSACTION_SALES_HAVALEH_ADJUSTMENT,
                'reference_type' => Invoice::class,
                'reference_id' => $invoice->id,
            ],
            $item->source_warehouse_id
        );
    }


    private function officialCodeForPreinvoiceConversion(PreinvoiceOrder $order): string
    {
        if (is_string($order->uuid) && preg_match('/^\d{5}$/', $order->uuid) === 1) {
            return $order->uuid;
        }

        $code = DocumentCodeGenerator::generateUnique5DigitCode(PreinvoiceOrder::class);
        $order->update(['uuid' => $code]);

        return $code;
    }

    private function assertItemStockAvailable(int $productId, int $variantId, int $quantity, ?int $source): void
    {
        app(PreinvoiceBundleStockService::class)->assertErpIncrease($productId, $variantId);
        if (! $source) {
            $this->centralInventoryService->assertVariantAvailable($variantId, $quantity);
            return;
        }

        SalesWarehouseSource::assertReservable($productId, $variantId, $source);
        if (WarehouseStockService::available($source, $productId, $variantId) < $quantity) {
            throw ValidationException::withMessages(['items' => 'موجودی آزاد شوروم کافی نیست.']);
        }
    }

    public function createFromFinancialRecord(int $preinvoiceOrderId, ?int $userId = null): Invoice
    {
        return DB::transaction(function () use ($preinvoiceOrderId, $userId) {
            $order = PreinvoiceOrder::query()->with('items')->lockForUpdate()->findOrFail($preinvoiceOrderId);

            if ($order->status !== 'finance_approved') {
                throw ValidationException::withMessages([
                    'financial' => 'فقط پیش‌فاکتور تایید مالی‌شده قابل تبدیل به حواله فروش است.',
                ]);
            }

            $existing = Invoice::query()->where('preinvoice_order_id', $order->id)->first();
            if ($existing) {
                return $existing;
            }

            $totals = SalesDocumentTotals::fromDocument($order);
            $subtotal = $totals['subtotal_before_discount'];
            $total = $totals['grand_total'];

            $invoice = Invoice::query()->create([
                'uuid' => $this->officialCodeForPreinvoiceConversion($order),
                'preinvoice_order_id' => $order->id,
                'document_date' => $order->display_document_date,
                'customer_id' => $order->customer_id,
                'customer_name' => $order->customer_name,
                'customer_mobile' => $order->customer_mobile,
                'customer_address' => $order->customer_address,
                'province_id' => $order->province_id,
                'city_id' => $order->city_id,
                'shipping_id' => $order->shipping_id,
                'shipping_price' => (int) $order->shipping_price,
                'discount_amount' => (int) $order->discount_amount,
                'discount_breakdown' => $order->discount_breakdown,
                'invoice_discount_type' => $order->invoice_discount_type,
                'invoice_discount_value' => $order->invoice_discount_value,
                'invoice_discount_amount' => (int) $order->invoice_discount_amount,
                'product_discount_amount' => (int) $order->product_discount_amount,
                'discount_allocation_mode' => $order->discount_allocation_mode,
                'subtotal' => $subtotal,
                'total' => $total,
                'status' => SalesHavalehStatusService::COLLECTING,
                'status_changed_at' => now(),
                'status_changed_by' => $userId,
            ]);

            foreach ($order->items as $item) {
                InvoiceItem::query()->create([
                    'invoice_id' => $invoice->id,
                    'product_id' => (int) $item->product_id,
                    'variant_id' => (int) $item->variant_id,
                    'source_warehouse_id' => $item->source_warehouse_id,
                    'quantity' => (int) $item->quantity,
                    'price' => (int) $item->price,
                    'line_total' => (int) $item->quantity * (int) $item->price,
                ]);

                $this->adjustSaleItemStock($invoice, $invoice->items()->where('variant_id', (int) $item->variant_id)->latest('id')->firstOrFail(), -((int) $item->quantity), StockMovement::REASON_SALE, 'کسر موجودی بابت ایجاد حواله فروش از رکورد مالی', null, null);
            }

            $this->ledgerService->syncInvoiceDebit($invoice);
            $this->historyService->log($invoice, 'created', null, null, null, 'ایجاد حواله فروش از رکورد مالی', $userId);

            return $invoice;
        });
    }


    public function completeCollectionAndTransferToWarehouse(Invoice $invoice, ?int $userId = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $userId) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $invoice->assertNotCancelled();

            if ((string) $invoice->collection_status === Invoice::COLLECTION_STATUS_COMPLETED) {
                return $invoice->fresh();
            }

            if (! in_array((string) $invoice->status, [
                SalesHavalehStatusService::COLLECTING,
                SalesHavalehStatusService::CHECKING_DISCREPANCY,
                SalesHavalehStatusService::FINAL_CHECK,
            ], true)) {
                abort(422, 'این فاکتور در وضعیت قابل انتقال از صف جمع‌آوری نیست.');
            }

            $oldStatus = (string) $invoice->status;
            $now = now();

            $invoice->update([
                'collection_status' => Invoice::COLLECTION_STATUS_COMPLETED,
                'collection_completed_at' => $now,
                'collection_completed_by' => $userId,
                'collection_transferred_to_warehouse_at' => $now,
                'collection_transferred_to_warehouse_by' => $userId,
                'status' => SalesHavalehStatusService::PACKING,
                'status_changed_at' => $now,
                'status_changed_by' => $userId,
            ]);

            $this->historyService->log(
                $invoice,
                'collection_transferred_to_warehouse',
                'status',
                $oldStatus,
                SalesHavalehStatusService::PACKING,
                'فاکتور جمع‌آوری و چک شد و به مرحله بسته‌بندی/انبار منتقل شد.',
                $userId
            );

            return $invoice->fresh();
        });
    }

    public function changeStatus(Invoice $invoice, string $newStatus, ?string $note = null, ?int $userId = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $newStatus, $note, $userId) {
            $user = auth()->user();

            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $invoice->assertNotCancelled();
            abort_if($invoice->hasApprovedSalesTerms(), 409, 'وضعیت این فاکتور فقط از صف جمع‌آوری یا ارسال بار تغییر می‌کند.');
            $oldStatus = (string) $invoice->status;
            $this->statusService->assertValidTransition($invoice, $newStatus, $user);

            $invoice->update([
                'status' => $newStatus,
                'status_changed_at' => now(),
                'status_changed_by' => $userId,
            ]);

            $this->historyService->log(
                $invoice,
                $newStatus === SalesHavalehStatusService::SHIPPED ? 'shipped' : 'status_changed',
                'status',
                $oldStatus,
                $newStatus,
                $note,
                $userId
            );

            return $invoice->fresh();
        });
    }

    public function cancelAndRestore(Invoice $invoice, ?string $reason = null, ?int $userId = null, ?string $note = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason, $userId, $note) {
            $invoice = Invoice::query()->with('items')->lockForUpdate()->findOrFail($invoice->id);
            $oldStatus = (string) $invoice->status;
            if ($invoice->isCancelled()) {
                return $invoice;
            }

            $hasAppliedReturn = SalesReturnDocument::query()
                ->where(fn ($query) => $query->where('invoice_id', $invoice->id)
                    ->orWhere(fn ($fromPurchases) => $fromPurchases->whereNull('invoice_id')
                        ->whereHas('items', fn ($rows) => $rows->where('return_quantity', '>', 0)
                            ->whereHas('invoiceItem', fn ($item) => $item->where('invoice_id', $invoice->id)))))
                ->whereIn('status', [SalesReturnDocument::STATUS_APPLIED, SalesReturnDocument::STATUS_PENDING_WAREHOUSE])
                ->lockForUpdate()
                ->exists();
            if ($hasAppliedReturn) {
                throw ValidationException::withMessages([
                    'invoice' => 'برای این فاکتور سند برگشت از فروش ثبت نهایی شده است یا سند برگشتی در انتظار دریافت انبار وجود دارد. ابتدا وضعیت برگشت از فروش را تعیین تکلیف کنید و سپس فاکتور را لغو نمایید.',
                ]);
            }

            $lockedItems = $invoice->items()->with(['product', 'variant'])->lockForUpdate()->get();
            $invoice->setRelation('items', $lockedItems);
            $stockWasNotDeducted = $invoice->stockWasNotDeducted();
            if (! $stockWasNotDeducted) {
                // Unknown site deductions must not create a compensating stock credit.
                $invoice->assertStockDeducted();
            }

            $queuedQuantity = $stockWasNotDeducted ? 0
                : (int) $invoice->items->sum(fn ($item) => max((int) $item->quantity, 0));

            $releasedShares = app(ReceiptAllocationService::class)->releaseOnCancellation($invoice, $userId);
            $this->ledgerService->voidInvoiceDebit($invoice, $reason ?: 'لغو فاکتور');

            $invoice->update([
                'status' => SalesHavalehStatusService::NOT_SHIPPED,
                'status_changed_at' => now(),
                'status_changed_by' => $userId,
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'cancellation_reason' => $reason,
                'cancellation_note' => $note,
            ]);

            if ($queuedQuantity > 0) {
                $this->warehouseInbound->queueInvoiceCancellation($invoice, $userId, $note ?: $reason, $releasedShares);
            }

            $description = 'کنسلی فاکتور ' . $invoice->uuid
                . ($stockWasNotDeducted ? ' بدون برگشت موجودی؛ موجودی هنگام صدور کسر نشده بود.' : ' و ارسال ' . number_format($queuedQuantity) . ' عدد به صف دریافت انبار.')
                . ' علت: ' . ($reason ?: 'ثبت نشده') . ($note ? ' | توضیحات: ' . $note : '');
            $this->historyService->log($invoice, 'cancelled', 'status', $oldStatus, SalesHavalehStatusService::NOT_SHIPPED, $description, $userId);
            ActivityLogger::log('invoice_cancelled', $invoice->fresh(), $stockWasNotDeducted
                ? 'فاکتور بدون کسر اولیهٔ موجودی لغو شد؛ رسید برگشت انبار ایجاد نشد.'
                : 'فاکتور لغو شد و اقلام آن در انتظار تأیید دریافت انبار قرار گرفت.', [
                'invoice_id' => $invoice->id,
                'invoice_uuid' => $invoice->uuid,
                'old_status' => $oldStatus,
                'new_status' => SalesHavalehStatusService::NOT_SHIPPED,
                'reason' => $reason,
                'note' => $note,
                'queued_quantity' => $queuedQuantity,
            ]);
            $this->markLinkedPreinvoiceCancelled($invoice, $reason ?: $note, $userId);

            $order = $invoice->preinvoiceOrder()
                ->lockForUpdate()
                ->first();

            if ($order && (string) $order->status !== PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE) {
                $oldPreinvoiceStatus = (string) $order->status;

                $order->update([
                    'status' => PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE,
                    'warehouse_reject_reason' => $note ?: 'کنسلی فاکتور و انتظار دریافت انبار',
                    'stock_frozen_until' => null,
                    'stock_released_at' => $order->stock_released_at ?: now(),
                ]);

                $order->reviews()->create([
                    'user_id' => $userId,
                    'action' => 'invoice_cancelled',
                    'reason' => $note ?: 'کنسلی فاکتور و انتظار دریافت انبار',
                    'before_items' => $order->items()->get()->toArray(),
                    'after_items' => $order->items()->get()->toArray(),
                ]);

                ActivityLogger::log('invoice_cancelled_preinvoice_cancelled', $order->fresh(), 'پیش‌فاکتور به دلیل کنسلی فاکتور مرتبط لغو شد.', [
                    'invoice_id' => $invoice->id,
                    'invoice_uuid' => $invoice->uuid,
                    'old_status' => $oldPreinvoiceStatus,
                    'new_status' => PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE,
                    'reason' => $reason ?? $note,
                ]);
            }

            return $invoice->fresh();
        });
    }


    private function hasCancellationStockReturn(Invoice $invoice): bool
    {
        return StockMovement::query()
            ->where('reference_type', Invoice::class)
            ->where('reference_id', (int) $invoice->id)
            ->where('transaction_type', StockMovement::TRANSACTION_SALES_HAVALEH_ADJUSTMENT . '_cancel')
            ->exists();
    }

    public function undoCancelAndReserve(Invoice $invoice, ?string $note = null, ?int $userId = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $note, $userId) {
            $invoice = Invoice::query()->with('items')->lockForUpdate()->findOrFail($invoice->id);
            $invoice->assertStockDeducted();
            if ((string) $invoice->status !== SalesHavalehStatusService::NOT_SHIPPED) {
                return $invoice;
            }

            $previousStatus = $invoice->histories()->where('action_type', 'cancelled')
                ->reorder()->orderByDesc('id')->value('old_value');
            $wasShipped = $previousStatus === Invoice::STATUS_SHIPPED;
            $dispatch = $invoice->dispatchReceipt()->lockForUpdate()->first();
            if (!isset(Invoice::statusLabels()[$previousStatus]) || $previousStatus === Invoice::STATUS_NOT_SHIPPED
                || $wasShipped !== (bool) $invoice->shipped_at
                || ($dispatch && (!$wasShipped || !$dispatch->dispatched_at?->equalTo($invoice->shipped_at)))
                || ($wasShipped && $invoice->usesDispatchFreight()
                    && (!$dispatch || (int) $invoice->shipping_price !== $dispatch->charged))) {
                throw ValidationException::withMessages(['invoice' => 'وضعیت پیش از کنسلی با سابقهٔ ارسال تطابق ندارد. ابتدا سوابق فاکتور و ارسال را بررسی کنید.']);
            }
            $debits = $this->ledgerService->invoiceDebits($invoice)->lockForUpdate()->get();
            if ($debits->count() > 1 || ($debits->isNotEmpty() && (int) $debits->first()->customer_id !== (int) $invoice->customer_id)) {
                throw ValidationException::withMessages(['invoice' => 'سند بدهکاری فاکتور نیاز به بررسی مالی دارد.']);
            }
            $pending = in_array($previousStatus, [Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION], true)
                || ($debits->isNotEmpty() && (int) $debits->first()->amount !== (int) $invoice->total);
            if (($debits->isEmpty() && $invoice->customer_id) || ($wasShipped && $pending)) {
                throw ValidationException::withMessages(['invoice' => 'مبلغ مصوب پیش از لغو مشخص نیست؛ بررسی مالی لازم است.']);
            }
            $restoredStatus = $pending ? Invoice::STATUS_PENDING_FINANCE_REAPPROVAL : match ($previousStatus) {
                Invoice::STATUS_PENDING_COLLECTION, Invoice::STATUS_WAREHOUSE_RECEIVED,
                Invoice::STATUS_READY_TO_SHIP, Invoice::STATUS_SHIPPED => $previousStatus,
                Invoice::STATUS_PENDING_WAREHOUSE_APPROVAL => Invoice::STATUS_PENDING_COLLECTION,
                default => Invoice::STATUS_COLLECTING,
            };

            // While the original debit is still excluded, check whether the
            // released balance has already been used for another sale.
            $invoice->setRelation('preinvoiceOrder', $invoice->preinvoiceOrder()->lockForUpdate()->first());
            if (app(DispatchReview::class)->verifiedCredit($invoice)) {
                app(CustomerCashCredit::class)->assertRestorable($invoice);
            }
            $receipt = $this->warehouseInbound->prepareInvoiceCancellationUndo($invoice, $userId, $note);
            if (!$receipt) {
                throw ValidationException::withMessages(['invoice' => $this->hasCancellationStockReturn($invoice)
                    ? 'برای لغو قبلی، ورود کالا به انبار ثبت شده است. ابتدا اصلاح انباری رسمی انجام شود.'
                    : 'رسید لغو فاکتور پیدا نشد. پیش از بازگردانی، سوابق انبار را بررسی کنید.']);
            }
            app(ReceiptAllocationService::class)->restoreAfterCancellation(
                $invoice, $receipt->source_meta['released_receipt_shares'] ?? null, $userId
            );

            $invoice->update([
                'status' => $restoredStatus,
                'status_changed_at' => now(),
                'status_changed_by' => $userId,
                'cancelled_at' => null,
                'cancelled_by' => null,
                'cancellation_reason' => null,
                'cancellation_note' => null,
            ]);

            // The original debit becomes effective with the invoice status. Keep
            // its amount, notes and identity even if a discrepancy awaits finance.
            $this->historyService->log($invoice, 'cancel_reverted', 'status', SalesHavalehStatusService::NOT_SHIPPED, $restoredStatus, $note ?: 'لغو کنسلی فاکتور توسط مالی', $userId);
            $this->restoreLinkedPreinvoiceAfterCancelUndo($invoice, $note, $userId);

            return $invoice->fresh();
        });
    }


    private function markLinkedPreinvoiceCancelled(Invoice $invoice, ?string $note, ?int $userId): void
    {
        $order = $invoice->preinvoiceOrder()
            ->lockForUpdate()
            ->first();

        if (! $order || (string) $order->status === PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE) {
            return;
        }

        $oldPreinvoiceStatus = (string) $order->status;
        $reason = $note ?: 'کنسلی فاکتور و برگشت موجودی';
        $itemsSnapshot = $order->items()->get()->toArray();

        $order->update([
            'status' => PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE,
            'warehouse_reject_reason' => $reason,
            'stock_frozen_until' => null,
            'stock_released_at' => $order->stock_released_at ?: now(),
        ]);

        $order->reviews()->create([
            'user_id' => $userId,
            'action' => 'invoice_cancelled',
            'reason' => $reason,
            'before_items' => $itemsSnapshot,
            'after_items' => $itemsSnapshot,
        ]);

        ActivityLogger::log('invoice_cancelled_preinvoice_cancelled', $order->fresh(), 'پیش‌فاکتور به دلیل کنسلی فاکتور مرتبط لغو شد.', [
            'invoice_id' => $invoice->id,
            'invoice_uuid' => $invoice->uuid,
            'old_status' => $oldPreinvoiceStatus,
            'new_status' => PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE,
            'reason' => $reason ?? $note,
        ]);
    }

    private function restoreLinkedPreinvoiceAfterCancelUndo(Invoice $invoice, ?string $note, ?int $userId): void
    {
        $order = $invoice->preinvoiceOrder()
            ->lockForUpdate()
            ->first();

        if (! $order) {
            return;
        }

        $oldPreinvoiceStatus = (string) $order->status;
        $reason = $note ?: 'لغو کنسلی فاکتور توسط مالی';
        $itemsSnapshot = $order->items()->get()->toArray();

        $order->update([
            'status' => PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE,
            'warehouse_reject_reason' => null,
            'stock_frozen_until' => null,
            'stock_released_at' => now(),
        ]);

        $order->reviews()->create([
            'user_id' => $userId,
            'action' => 'invoice_cancel_reverted',
            'reason' => $reason,
            'before_items' => $itemsSnapshot,
            'after_items' => $itemsSnapshot,
        ]);

        ActivityLogger::log('invoice_cancel_reverted_preinvoice_restored', $order->fresh(), 'کنسلی پیش‌فاکتور به دلیل لغو کنسلی فاکتور مرتبط برگشت خورد.', [
            'invoice_id' => $invoice->id,
            'invoice_uuid' => $invoice->uuid,
            'old_status' => $oldPreinvoiceStatus,
            'new_status' => PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE,
            'reason' => $reason ?? $note,
        ]);
    }
}
