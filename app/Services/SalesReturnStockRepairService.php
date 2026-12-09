<?php

namespace App\Services;

use App\Models\{SalesReturnDocument, SalesReturnDocumentItem, SalesReturnCorrection, WarehouseInboundReceipt, WarehouseInboundReceiptItem, StockMovement, WarehouseStock, ProductVariant};
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Administrative reconciliation of missing historical returns stock. Never posts money or central stock. */
class SalesReturnStockRepairService
{
    public function preview(SalesReturnDocument $doc): array
    {
        $doc->load('items.destinationWarehouse');
        if (!$doc->isApplied() || $doc->return_flow !== null) {
            throw ValidationException::withMessages(['document' => 'ترمیم فقط برای سند تاریخی نهایی‌شده مجاز است.']);
        }
        $receipts = WarehouseInboundReceipt::where('source_type', 'sales_return')->where('source_id', $doc->id)->pluck('id');
        $receiptItems = WarehouseInboundReceiptItem::whereIn('receipt_id', $receipts)->pluck('id');
        $corrections = SalesReturnCorrection::where('document_id', $doc->id)->where('status', 'applied')->pluck('id');
        $movements = StockMovement::where(function ($q) use ($doc, $receiptItems, $corrections) {
            $q->where(fn($r) => $r->where('reference_type', SalesReturnDocumentItem::class)->whereIn('reference_id', $doc->items->pluck('id')))
                ->orWhere(fn($r) => $r->where('reference_type', SalesReturnDocument::class)->where('reference_id', $doc->id))
                ->orWhere(fn($r) => $r->where('reference_type', WarehouseInboundReceiptItem::class)->whereIn('reference_id', $receiptItems))
                ->orWhere(fn($r) => $r->where('reference_type', SalesReturnCorrection::class)->whereIn('reference_id', $corrections));
        })->orderBy('id')->get();
        $lines = []; $skipped = [];
        $groups = $doc->items->filter(fn($i) => (int)$i->return_quantity > 0 && $i->destinationWarehouse?->type === 'return')
            ->groupBy(fn($i) => $i->destination_warehouse_id.':'.$i->product_id.':'.($i->product_variant_id ?? 0));
        foreach ($groups as $key => $items) {
            $item = $items->first();
            $expected = (int)$items->sum('return_quantity');
            $effects = $movements->filter(fn($m) => (int)$m->warehouse_id === (int)$item->destination_warehouse_id && (int)$m->product_id === (int)$item->product_id && (int)$m->product_variant_id === (int)$item->product_variant_id);
            $net = (int)$effects->sum(fn($m) => $m->type === 'in' ? (int)$m->quantity : -(int)$m->quantity);
            if ($net === $expected) continue;
            $reason = null;
            if ($net < 0 || $net > $expected) $reason = 'گردش مرتبط نامعتبر یا بیش از مقدار سند است.';
            if (!$item->destinationWarehouse->is_active) $reason = 'انبار مرجوعی غیرفعال است.';
            if (!$item->product_variant_id || !ProductVariant::whereKey($item->product_variant_id)->where('product_id', $item->product_id)->exists()) $reason = 'ارتباط تنوع کالا معتبر نیست.';
            $stocks = WarehouseStock::where('warehouse_id', $item->destination_warehouse_id)->where('product_id', $item->product_id)->where('product_variant_id', $item->product_variant_id)->get();
            if ($stocks->count() > 1) $reason = 'رکورد موجودی تکراری است.';
            $counted = StockMovement::where('warehouse_id', $item->destination_warehouse_id)->where('product_id', $item->product_id)->where('product_variant_id', $item->product_variant_id)
                ->where('created_at', '>=', $doc->created_at)->where(function ($q) {
                    $q->whereIn('reason', ['adjustment', 'stocktake', 'stock_count', 'inventory_count'])->orWhere('transaction_type', 'stocktake_adjustment');
                })->exists();
            // A count confirming the same quantity emits no stock movement.
            if (Schema::hasTable('stock_count_document_items')) {
                $counted = $counted || DB::table('stock_count_document_items as i')->join('stock_count_documents as d', 'd.id', '=', 'i.document_id')
                    ->where('d.warehouse_id', $item->destination_warehouse_id)->where('d.status', 'finalized')->where('d.finalized_at', '>=', $doc->created_at)
                    ->where('i.product_id', $item->product_id)->where('i.product_variant_id', $item->product_variant_id)->whereNotNull('i.actual_quantity')->exists();
            }
            if ($counted) $reason = 'این قلم پس از سند در انبار مرجوعی تعدیل یا شمارش شده؛ تطبیق دستی لازم است.';
            $line = ['key' => $key, 'item_id' => (int)$item->id, 'product_id' => (int)$item->product_id, 'variant_id' => (int)$item->product_variant_id,
                'warehouse_id' => (int)$item->destination_warehouse_id, 'expected' => $expected, 'net' => $net, 'quantity' => $expected - $net,
                'stock_before' => (int)($stocks->first()?->quantity ?? 0), 'stock_updated_at' => $stocks->first()?->updated_at?->toISOString()];
            if ($reason) $skipped[] = $line + ['reason' => $reason]; else $lines[] = $line;
        }
        usort($lines, fn($a, $b) => $a['variant_id'] <=> $b['variant_id'] ?: $a['warehouse_id'] <=> $b['warehouse_id']);
        return ['lines' => $lines, 'skipped' => $skipped, 'version' => hash('sha256', json_encode([$doc->getAttributes(), $doc->items->map->getAttributes()->all(), $movements->map->getAttributes()->all(), $lines, $skipped]))];
    }

    public function repair(SalesReturnDocument $document, string $version, int $actor): array
    {
        return DB::transaction(function () use ($document, $version, $actor) {
            $doc = SalesReturnDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            $plan = $this->preview($doc);
            if (!hash_equals($plan['version'], $version)) throw ValidationException::withMessages(['version' => 'سند یا موجودی تغییر کرده؛ ترمیم را دوباره بررسی کنید.']);
            $written = [];
            foreach ($plan['lines'] as $line) {
                ProductVariant::whereKey($line['variant_id'])->lockForUpdate()->firstOrFail();
                $stock = WarehouseStock::where('warehouse_id', $line['warehouse_id'])->where('product_id', $line['product_id'])->where('product_variant_id', $line['variant_id'])->lockForUpdate()->first();
                if ((int)($stock?->quantity ?? 0) !== $line['stock_before']) throw ValidationException::withMessages(['stock' => 'موجودی هم‌زمان تغییر کرده است.']);
                $after = WarehouseStockService::change($line['warehouse_id'], $line['product_id'], $line['quantity'], $line['variant_id']);
                $movement = StockMovement::create(['product_id' => $line['product_id'], 'product_variant_id' => $line['variant_id'], 'warehouse_id' => $line['warehouse_id'],
                    'user_id' => $actor, 'type' => 'in', 'reason' => 'return', 'transaction_type' => 'sales_return_stock_repair', 'quantity' => $line['quantity'],
                    'stock_before' => $line['stock_before'], 'stock_after' => (int)$after->quantity, 'reference_type' => SalesReturnDocumentItem::class,
                    'reference_id' => $line['item_id'], 'reference' => $doc->document_number, 'note' => 'ترمیم ورود ثبت‌نشده مرجوعی سند '.$doc->document_number.'؛ بدون تغییر حساب مشتری']);
                $written[] = $line + ['movement_id' => $movement->id, 'stock_after' => (int)$after->quantity];
            }
            if ($written) ActivityLogger::logForActor($actor, 'sales_return.missing_stock_repaired', $doc, 'ترمیم موجودی مرجوعیِ ثبت‌نشده بدون ثبت مالی مجدد', ['lines' => $written, 'skipped' => $plan['skipped']]);
            return ['written' => $written, 'skipped' => $plan['skipped']];
        }, 3);
    }
}
