<?php

namespace App\Services;

use App\Models\PreinvoiceOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesQuotaApproval;
use App\Models\Warehouse;
use App\Support\SalesWorkflow;
use Illuminate\Validation\ValidationException;

/** Order identity for quota purposes. Prices, row IDs and notes are deliberately excluded. */
final class SalesQuotaDocument
{
    public static function isLiveReferral(PreinvoiceOrder $order): bool
    {
        return $order->status === PreinvoiceOrder::STATUS_PENDING_FINANCE && $order->sales_stage === 'returned'
            && SalesWorkflow::enabled() && !$order->stock_released_at && $order->stock_frozen_until?->isFuture();
    }

    public static function editableStage(PreinvoiceOrder $order): bool
    {
        return in_array($order->status, [PreinvoiceOrder::STATUS_DRAFT, PreinvoiceOrder::STATUS_RETURNED_TO_SALES,
            PreinvoiceOrder::STATUS_RESERVATION_EXPIRED], true) || self::isLiveReferral($order);
    }

    public static function saved(PreinvoiceOrder $order): array
    {
        return self::canonical($order->items()->get(['product_id','variant_id','source_warehouse_id','quantity'])->toArray());
    }

    /** Fold split rows and normalize an explicit central warehouse to the default source. */
    public static function canonical(array $rows, ?array $sources = null): array
    {
        $sourceIds = array_unique(array_filter(array_map('intval', array_column($rows, 'source_warehouse_id'))));
        // A preview or status GET must never create a missing central warehouse.
        $sources ??= $sourceIds ? Warehouse::whereIn('id', $sourceIds)->pluck('type', 'id')->all() : [];
        $groups = [];
        foreach ($rows as $item) {
            $id = (int) $item['product_id'];
            $variant = (int) ($item['variant_id'] ?? 0);
            $source = (int) ($item['source_warehouse_id'] ?? 0);
            if ($source && !in_array($sources[$source] ?? null, ['central','showroom'], true)) {
                throw ValidationException::withMessages(['source_warehouse_id' => 'انبار انتخابی مجاز نیست. انبار مرکزی یا شوروم را انتخاب کنید.']);
            }
            $warehouse = $source && $sources[$source] === 'showroom' ? $source : null;
            $key = $id.':'.$variant.':'.($warehouse ?? 0);
            $groups[$key] ??= ['product_id'=>$id, 'variant_id'=>$variant, 'source_warehouse_id'=>$warehouse, 'quantity'=>0];
            $groups[$key]['quantity'] += (int) $item['quantity'];
        }
        ksort($groups, SORT_STRING);
        return array_values($groups);
    }

    public static function version(PreinvoiceOrder $order, array $saved): string
    {
        return hash('sha256', json_encode([
            $order->id, $order->uuid, (int) $order->created_by, (int) ($order->seller_id ?: $order->created_by),
            (int) $order->customer_id, $order->status, $saved,
        ], JSON_THROW_ON_ERROR));
    }

    public static function forRequest(PreinvoiceOrder $order, array $input): array
    {
        $saved = self::saved($order);
        $version = self::version($order, $saved);
        if (isset($input['customer_id']) && (int) $input['customer_id'] !== (int) $order->customer_id) {
            abort(409, 'مشتری سند تغییر کرده است. ابتدا مشتری را در پیش‌فاکتور ذخیره کنید و دوباره سهمیه را بررسی کنید.');
        }
        $lines = $saved;
        if (isset($input['products'])) {
            $lines = self::canonical(array_map(fn ($item) => [
                'product_id'=>$item['id'], 'variant_id'=>$item['variety_id'],
                'source_warehouse_id'=>$item['source_warehouse_id'] ?? null, 'quantity'=>$item['quantity'],
            ], $input['products']));
        }
        $proposed = $saved !== $lines;
        if ($proposed && ($order->status === PreinvoiceOrder::STATUS_DRAFT || !self::editableStage($order))) {
            abort(409, 'اقلام فرم با نسخه ذخیره‌شده یکسان نیست. پس از پایان ذخیره پیش‌نویس دوباره بررسی کنید.');
        }
        // A returned document stays untouched. Only the server-resolved proposal is shown to the manager.
        $snapshot = $proposed ? self::proposalSnapshot($lines) : null;
        return compact('lines', 'version', 'snapshot');
    }

    private static function proposalSnapshot(array $lines): array
    {
        $products = Product::whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');
        $variants = ProductVariant::whereIn('id', array_column($lines, 'variant_id'))->get()->keyBy('id');
        $sources = Warehouse::where('type', 'showroom')->where('is_active', true)
            ->whereIn('id', array_filter(array_column($lines, 'source_warehouse_id')))->pluck('name', 'id');
        $snapshot = [];
        foreach ($lines as $item) {
            $product = $products->get($item['product_id']);
            $variant = $variants->get($item['variant_id']);
            $source = $item['source_warehouse_id'];
            if (!$product || !$product->allowsErpSales() || !$variant || (int) $variant->product_id !== $item['product_id']
                || !$variant->is_active || !$variant->sales_enabled || ($source && !$sources->has($source))) {
                throw ValidationException::withMessages(['request'=>'یکی از اقلام یا انبارهای انتخابی معتبر نیست. اقلام پیش‌فاکتور را بررسی کنید.']);
            }
            $snapshot[] = $item + [
                'product'=>$product->name, 'variant'=>$variant->variant_name, 'code'=>$variant->variant_code,
                'warehouse'=>$source ? $sources->get($source) : 'انبار مرکزی', 'proposed'=>true,
            ];
        }
        return $snapshot;
    }

    public static function proposal(SalesQuotaApproval $approval, ?array $sources = null): ?array
    {
        $snapshot = $approval->document_snapshot ?? [];
        return !empty($snapshot[0]['proposed']) ? self::canonical($snapshot, $sources) : null;
    }

    public static function centralQuantities(array $lines): array
    {
        $quantities = [];
        foreach ($lines as $line) {
            if (!$line['source_warehouse_id']) {
                $quantities[$line['product_id'].':'.$line['variant_id']] = $line['quantity'];
            }
        }
        return $quantities;
    }
}
