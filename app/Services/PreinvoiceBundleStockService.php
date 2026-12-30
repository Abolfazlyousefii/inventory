<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pre-invoice availability and stock movements for physical items and automatic bundles.
 * Automatic bundles have no physical SKU stock: their allocated components are the stock.
 */
final class PreinvoiceBundleStockService
{
    public function constrainSalesVariants(Builder $query): Builder
    {
        return $query->active()->where('sales_enabled',true)->where(function(Builder $q) {
            $q->where(fn(Builder $central)=>$this->constrainAvailableVariants($central))
                ->orWhereHas('warehouseStocks',fn($stock)=>$stock->where('quantity','>',0)->whereHas('warehouse',fn($warehouse)=>$warehouse->where('type','showroom')->where('is_active',true)->whereNull('parent_id')));
        });
    }

    public function constrainAvailableVariants(Builder $query): Builder
    {
        return $query->active()->where('sales_enabled', true)->where(function (Builder $q) {
            $q->where('stock', '>', 0)
                ->orWhere(function (Builder $automatic) {
                    $automatic->whereHas('product', fn (Builder $product) => $product
                        ->where('is_bundle', true)->where('bundle_stock_mode', 'automatic'))
                        ->whereExists(fn ($parts) => $parts->selectRaw('1')
                            ->from('product_bundle_components as recipe')
                            ->whereColumn('recipe.bundle_variant_id', 'product_variants.id'))
                        // All recipe components must have protected stock for at least one bundle.
                        ->whereNotExists(fn ($parts) => $parts->selectRaw('1')
                            ->from('product_bundle_components as recipe')
                            ->leftJoin('bundle_component_allocations as allocation', function ($join) {
                                $join->on('allocation.bundle_variant_id', '=', 'recipe.bundle_variant_id')
                                    ->on('allocation.component_variant_id', '=', 'recipe.component_variant_id');
                            })
                            ->leftJoin('product_variants as part_variant', 'part_variant.id', '=', 'recipe.component_variant_id')
                            ->leftJoin('products as part_product', 'part_product.id', '=', 'part_variant.product_id')
                            ->whereColumn('recipe.bundle_variant_id', 'product_variants.id')
                            ->whereRaw('(COALESCE(allocation.remaining, 0) < recipe.quantity OR COALESCE(part_variant.is_active, 0) = 0 OR COALESCE(part_variant.sales_enabled, 0) = 0 OR COALESCE(part_product.is_sellable, 0) = 0 OR COALESCE(part_product.is_bundle, 0) <> 0)'));
                });
        });
    }

    public function isAutomatic(int $productId, int $variantId): bool
    {
        return ProductVariant::query()->whereKey($variantId)->where('product_id', $productId)
            ->whereHas('product', fn (Builder $q) => $q->where('is_bundle', true)
                ->where('bundle_stock_mode', 'automatic'))->exists();
    }

    public function free(int $productId, int $variantId, ?int $sourceWarehouseId = null): int
    {
        if ($sourceWarehouseId) return WarehouseStockService::available($sourceWarehouseId,$productId,$variantId);
        return $this->isAutomatic($productId, $variantId)
            ? app(AutomaticBundleAvailabilityService::class)->available($variantId)
            : WarehouseStockService::available(WarehouseStockService::centralWarehouseId(), $productId, $variantId);
    }

    /** Only new units are subject to today's channel. Keep existing reservations releasable. */
    public function assertErpIncrease(int $productId, int $variantId): void
    {
        $product = Product::query()->whereKey($productId)->lockForUpdate()->firstOrFail();
        if (! $product->isManagedBundle()) return;

        if (! $product->allowsErpSales() || ! $product->variants()->whereKey($variantId)
            ->active()->where('sales_enabled', true)->where('sell_price', '>', 0)->lockForUpdate()->first()) {
            throw ValidationException::withMessages(['items' => 'فروش مستقیم این بسته در ERP مجاز نیست.']);
        }
    }

    public function reserve(int $productId, int $variantId, int $quantity, ?int $sourceWarehouseId = null): void
    {
        if ($quantity <= 0) return;
        $this->assertErpIncrease($productId, $variantId);
        if ($sourceWarehouseId) {
            SalesWarehouseSource::assertReservable($productId,$variantId,$sourceWarehouseId);
            WarehouseStockService::changeForReservation($sourceWarehouseId, $productId, -$quantity, $variantId);
            return;
        }
        app(InventoryCountFreezeService::class)->assertProduct($productId);
        if (! $this->isAutomatic($productId, $variantId)) {
            WarehouseStockService::changeForReservation(WarehouseStockService::centralWarehouseId(), $productId, -$quantity, $variantId);
            return;
        }

        $requirements = $this->requirements($variantId, $quantity);
        // Allocation service locks the bundle and all component rows and rejects shortages.
        app(BundleComponentAllocationService::class)->reserve([$variantId => $requirements]);
    }

    public function release(int $productId, int $variantId, int $quantity, ?int $sourceWarehouseId = null): void
    {
        if ($sourceWarehouseId) {
            if ($quantity>0) WarehouseStockService::changeForReservation($sourceWarehouseId, $productId, $quantity, $variantId);
            return;
        }
        if ($quantity <= 0) return;
        if (! $this->isAutomatic($productId, $variantId)) {
            WarehouseStockService::changeForReservation(WarehouseStockService::centralWarehouseId(), $productId, $quantity, $variantId);
            return;
        }
        app(BundleComponentAllocationService::class)->restoreByBundle([
            $variantId => $this->requirements($variantId, $quantity),
        ]);
    }

    private function requirements(int $variantId, int $quantity): array
    {
        $recipe = DB::table('product_bundle_components')->where('bundle_variant_id', $variantId)
            ->orderBy('component_variant_id')->lockForUpdate()->pluck('quantity', 'component_variant_id');
        if ($recipe->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'ترکیب بسته تعریف نشده است.']);
        }
        $required = [];
        foreach ($recipe as $partId => $perBundle) {
            $perBundle = (int) $perBundle;
            if ($perBundle < 1 || $quantity > intdiv(PHP_INT_MAX, $perBundle)) {
                throw ValidationException::withMessages(['items' => 'تعداد قطعات بسته نامعتبر است.']);
            }
            $required[(int) $partId] = $quantity * $perBundle;
        }
        ksort($required, SORT_NUMERIC);
        return $required;
    }
}
