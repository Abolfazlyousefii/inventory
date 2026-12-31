<?php

namespace App\Services;

use App\Exceptions\WeeklyQuotaSnapshotConflict;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use App\Services\AriyajanebiSyncService;
use App\Support\SiteSellableWarehouseScope;

class WarehouseStockService
{
    /** Prevent recursion: expired-hold release itself uses this stock service. */
    private static bool $siteExpiryRunning = false;

    private static ?int $reservationLevel = null;
    private static ?int $reservationCentralId = null;

    /** Only the central warehouse identity is stable during a reservation attempt. */
    public static function withinReservation(callable $work): mixed
    {
        if (self::$reservationCentralId !== null || DB::transactionLevel() === 0) {
            return $work();
        }
        $previousLevel = self::$reservationLevel;
        self::$reservationLevel = DB::transactionLevel();
        try {
            return $work();
        } finally {
            self::$reservationCentralId = null;
            self::$reservationLevel = $previousLevel;
        }
    }

    private static function reclaimExpiredSiteHolds(): void
    {
        if (!config('services.request_driven_site_stock', false) || self::$siteExpiryRunning) return;
        self::$siteExpiryRunning = true;
        try {
            app(SiteOrderStockHoldService::class)->expireUnpaid(10);
        } catch (\Throwable $e) {
            Log::warning('Deferred Site hold expiry during warehouse stock operation.', [
                'exception' => $e::class, 'message' => $e->getMessage(),
            ]);
        } finally {
            self::$siteExpiryRunning = false;
        }
    }

    private static function stockTransaction(\Closure $write): WarehouseStock
    {
        // Savepoints cannot refresh a parent's snapshot. Let the owner handle any failure.
        if (DB::transactionLevel() > 0) {
            return DB::transaction($write);
        }

        for ($attempt = 1; ; ++$attempt) {
            $finished = false;
            try {
                return DB::transaction(static function () use ($write, &$finished) {
                    $stock = $write();
                    $finished = true;
                    return $stock;
                });
            } catch (WeeklyQuotaSnapshotConflict $conflict) {
                // Never repeat a completed write if a post-commit callback fails.
                if ($finished || $attempt >= 3) {
                    throw $conflict;
                }
            }
        }
    }

    public static function change(int $warehouseId, int $productId, int $delta, ?int $variantId = null): WarehouseStock
    {
        return self::applyChange($warehouseId, $productId, $delta, $variantId, true);
    }

    public static function changeForReservation(int $warehouseId, int $productId, int $delta, int $variantId): void
    {
        self::applyChange($warehouseId, $productId, $delta, $variantId, false);
    }

    private static function applyChange(int $warehouseId, int $productId, int $delta, ?int $variantId, bool $loadRelations): WarehouseStock
    {
        self::reclaimExpiredSiteHolds();
        return self::stockTransaction(function () use ($warehouseId, $productId, $variantId, $delta, $loadRelations) {
            app(InventoryCountFreezeService::class)->assertProduct($productId,$warehouseId);
            self::assertVariantBelongsToProduct($productId, $variantId);

            $stock = self::lockOrCreateStock($warehouseId, $productId, $variantId);

            $newQty = (int) $stock->quantity + $delta;

            if ($newQty < 0) {
                throw ValidationException::withMessages([
                    'items' => "متأسفیم! موجودی این مدل/تنوع در انبار مبدا کافی نیست. "
                               . "موجودی فعلی: {$stock->quantity} عدد. لطفاً تعداد را کاهش دهید.",
                ]);
            }

            $stock->update([
                'quantity' => $newQty,
            ]);

            if ($variantId) {
                self::syncVariantStockFromCentral((int) $variantId);
            }
            self::syncProductStockFromCentral($productId);
            if ($variantId === null) {
                self::syncWarehouseProductAggregate($warehouseId, $productId);
            }
            self::syncExternalProductIfCentralWarehouse($warehouseId, $productId);

            return $loadRelations ? $stock->fresh(['warehouse', 'product', 'variant']) : $stock;
        });
    }

    public static function set(int $warehouseId, int $productId, int $variantId, int $quantity): WarehouseStock
    {
        self::reclaimExpiredSiteHolds();
        return self::stockTransaction(function () use ($warehouseId, $productId, $variantId, $quantity) {
            app(InventoryCountFreezeService::class)->assertProduct($productId,$warehouseId);
            if ($quantity < 0) {
                abort(422, 'موجودی نمی‌تواند منفی باشد.');
            }

            self::assertVariantBelongsToProduct($productId, $variantId);

            $stock = self::lockOrCreateStock($warehouseId, $productId, $variantId);

            $stock->update([
                'quantity' => $quantity,
            ]);

            if ($variantId) {
                self::syncVariantStockFromCentral((int) $variantId);
            }
            self::syncProductStockFromCentral($productId);
            self::syncWarehouseProductAggregate($warehouseId, $productId);
            self::syncExternalProductIfCentralWarehouse($warehouseId, $productId);

            return $stock->fresh(['warehouse', 'product', 'variant']);
        });
    }

    public static function available(int $warehouseId, int $productId, ?int $variantId = null): int
    {
        self::reclaimExpiredSiteHolds();
        // Treat 0 or negative as "no variant" (null)
        if ($variantId !== null && $variantId <= 0) {
            $variantId = null;
        }

        self::assertVariantBelongsToProduct($productId, $variantId);
        $quantity = WarehouseStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('product_variant_id', $variantId)
            ->value('quantity');

        return max(0, (int) ($quantity ?? 0));
    }

    public static function syncVariantStockFromCentral(int $variantId): void
    {
        $variant = ProductVariant::query()
            ->whereKey($variantId)
            ->first();

        if (!$variant) {
            return;
        }

        $centralId = self::centralWarehouseId();

        $centralQty = (int) WarehouseStock::query()
            ->where('warehouse_id', $centralId)
            ->where('product_variant_id', $variantId)
            ->sum('quantity');

        $variant->update([
            'stock' => max(0, $centralQty),
        ]);
    }

    public static function syncProductStockFromCentral(int $productId): void
    {
        self::writeProductStockFromCentral($productId);
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(function () use ($productId) {
                try {
                    // Re-read after the outer transaction commits. Lock the projection
                    // first, then start a fresh non-locking stock snapshot. This avoids
                    // both stale REPEATABLE READ totals and cross-variant stock locks.
                    DB::transaction(function () use ($productId) {
                        if (Product::query()->whereKey($productId)->lockForUpdate()->first(['id'])) {
                            self::writeProductStockFromCentral($productId);
                        }
                    }, 3);
                } catch (\Throwable $exception) {
                    // Physical stock is already committed; never report a failed sale
                    // and invite a duplicate retry because a display refresh failed.
                    Log::error('Committed product stock projection refresh failed.', [
                        'product_id' => $productId, 'exception' => $exception::class,
                        'message' => $exception->getMessage(),
                    ]);
                }
            });
        }
    }

    private static function writeProductStockFromCentral(int $productId): void
    {
        $centralId = self::centralWarehouseId();
        $hasVariants = ProductVariant::query()->where('product_id', $productId)->exists();

        $centralQty = (int) WarehouseStock::query()
            ->where('warehouse_id', $centralId)
            ->where('product_id', $productId)
            ->when($hasVariants, fn ($query) => $query->whereNotNull('product_variant_id'), fn ($query) => $query->whereNull('product_variant_id'))
            ->sum('quantity');
        Product::query()
            ->whereKey($productId)
            ->update([
                'stock' => max(0, $centralQty),
            ]);
    }

    public static function syncProductSummaryFromVariants(int $productId): void
    {
        // Compatibility projection for legacy inventory callers. The Phase 5
        // commercial projection is ProductVariantStructureService::recalculateProductSummary().
        $product = Product::query()
            ->with('variants')
            ->whereKey($productId)
            ->first();

        if (!$product) {
            return;
        }

        $summaryUpdate = [
            'stock' => max(0, (int) $product->variants->sum('stock')),
        ];

        $minSellPrice = $product->variants
            ->where('is_active', true)
            ->where('sell_price', '>', 0)
            ->min('sell_price');

        if ($minSellPrice !== null && (int) $minSellPrice > 0) {
            $summaryUpdate['price'] = (int) $minSellPrice;
        }

        $product->update($summaryUpdate);
    }

    public static function syncAllCentralVariantStocksFromVariants(bool $confirmed = false): void
    {
        if (! $confirmed) {
            abort(422, 'همگام‌سازی گروهی warehouse_stocks از product_variants فقط با تایید مدیر مجاز است.');
        }

        $centralId = self::centralWarehouseId();

        DB::transaction(function () use ($centralId) {
            ProductVariant::query()
                ->orderBy('id')
                ->chunkById(200, function ($variants) use ($centralId) {
                    foreach ($variants as $variant) {
                        $productId = (int) $variant->product_id;
                        $variantId = (int) $variant->id;
                        $qty = max(0, (int) ($variant->stock ?? 0));

                        if ($productId <= 0 || $variantId <= 0) {
                            continue;
                        }

                        $stock = WarehouseStock::query()
                            ->where('warehouse_id', $centralId)
                            ->where('product_id', $productId)
                            ->where('product_variant_id', $variantId)
                            ->lockForUpdate()
                            ->first();

                        if ($stock) {
                            $stock->update([
                                'quantity' => $qty,
                            ]);
                        } else {
                            WarehouseStock::create([
                                'warehouse_id' => $centralId,
                                'product_id' => $productId,
                                'product_variant_id' => $variantId,
                                'quantity' => $qty,
                            ]);
                        }

                        self::syncVariantStockFromCentral($variantId);
                        self::syncProductStockFromCentral($productId);
                    }
                });
        });
    }

    public static function migrateSingleVariantOldWarehouseStocks(bool $confirmed = false): void
    {
        if (! $confirmed) {
            abort(422, 'مهاجرت موجودی قدیمی فقط با تایید مدیر و پس از بررسی idempotency مجاز است.');
        }

        DB::transaction(function () {
            WarehouseStock::query()
                ->whereNull('product_variant_id')
                ->orderBy('id')
                ->chunkById(200, function ($stocks) {
                    foreach ($stocks as $oldStock) {
                        $variants = ProductVariant::query()
                            ->where('product_id', (int) $oldStock->product_id)
                            ->get(['id']);

                        if ($variants->count() !== 1) {
                            continue;
                        }

                        $variantId = (int) $variants->first()->id;

                        $existing = WarehouseStock::query()
                            ->where('warehouse_id', (int) $oldStock->warehouse_id)
                            ->where('product_id', (int) $oldStock->product_id)
                            ->where('product_variant_id', $variantId)
                            ->lockForUpdate()
                            ->first();

                        if ($existing) {
                            $existing->update([
                                'quantity' => (int) $existing->quantity + (int) $oldStock->quantity,
                            ]);
                        } else {
                            WarehouseStock::create([
                                'warehouse_id' => (int) $oldStock->warehouse_id,
                                'product_id' => (int) $oldStock->product_id,
                                'product_variant_id' => $variantId,
                                'quantity' => max(0, (int) $oldStock->quantity),
                            ]);
                        }

                        $oldStock->delete();

                        self::syncVariantStockFromCentral($variantId);
                        self::syncProductStockFromCentral((int) $oldStock->product_id);
                    }
                });
        });
    }


    private static function assertVariantBelongsToProduct(int $productId, ?int $variantId): void
    {
        if ($productId <= 0 || ! Product::query()->whereKey($productId)->exists()) {
            throw ValidationException::withMessages([
                'product_id' => 'امکان اصلاح موجودی این قلم وجود ندارد؛ ارتباط کالا نامعتبر است.',
            ]);
        }

        if ($variantId !== null && $variantId <= 0) {
            throw ValidationException::withMessages([
                'variant_id' => 'امکان اصلاح موجودی این قلم وجود ندارد؛ ارتباط تنوع نامعتبر است.',
            ]);
        }

        if (!$variantId) {
            $hasVariants = ProductVariant::query()->where('product_id', $productId)->exists();

            if ($hasVariants) {
                throw ValidationException::withMessages([
                    'variant_id' => 'برای کالای دارای تنوع، انتخاب تنوع الزامی است.',
                ]);
            }

            return;
        }

        $exists = ProductVariant::query()
            ->whereKey($variantId)
            ->where('product_id', $productId)
            ->exists();

        if (!$exists) {
            throw ValidationException::withMessages([
                'variant_id' => 'تنوع انتخاب‌شده برای این محصول معتبر نیست.',
            ]);
        }
    }

    private static function lockOrCreateStock(int $warehouseId, int $productId, ?int $variantId): WarehouseStock
    {
        $stock = WarehouseStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('product_variant_id', $variantId)
            ->lockForUpdate()
            ->first();

        if ($stock) {
            return $stock;
        }

        return WarehouseStock::create([
            'warehouse_id' => $warehouseId,
            'product_id' => $productId,
            'product_variant_id' => $variantId,
            'quantity' => 0,
        ]);
    }

    private static function ensureStockExists(int $warehouseId, int $productId, ?int $variantId): WarehouseStock
    {
        $stock = WarehouseStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('product_variant_id', $variantId)
            ->first();

        if ($stock) {
            return $stock;
        }

        return WarehouseStock::create([
            'warehouse_id' => $warehouseId,
            'product_id' => $productId,
            'product_variant_id' => $variantId,
            'quantity' => 0,
        ]);
    }



    private static function syncExternalProductIfCentralWarehouse(int $warehouseId, int $productId): void
    {
        if ($warehouseId !== self::centralWarehouseId()) {
            return;
        }

        if (app()->environment('testing')) {
            return;
        }

        DB::afterCommit(function () use ($productId) {
            try {
                $product = Product::query()
                    ->whereKey($productId)
                    ->first();

                if (! $product) {
                    return;
                }

                AriyajanebiSyncService::syncProduct($product);
            } catch (\Throwable $exception) {
                Log::warning('Ariyajanebi product sync failed after warehouse stock change.', [
                    'product_id' => $productId,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            }
        });
    }

    private static function syncWarehouseProductAggregate(int $warehouseId, int $productId): void
    {
        // A return/branch warehouse must never replace the central sellable projection.
        if ($warehouseId !== self::centralWarehouseId()) {
            return;
        }
        if (ProductVariant::query()->where('product_id', $productId)->exists()) {
            return;
        }

        $total = (int) WarehouseStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->whereNull('product_variant_id')
            ->sum('quantity');

        Product::query()
            ->whereKey($productId)
            ->update(['stock' => max(0, $total)]);
    }

    /** @return list<int> */
    public static function siteSellableWarehouseIds(): array
    {
        $configured = config('inventory.site_sellable_warehouse_ids', []);
        $ids = SiteSellableWarehouseScope::resolve(self::centralWarehouseId(), $configured);
        // Reject a stale or inactive explicitly permitted warehouse rather than
        // silently counting stock outside the authorized store-front scope.
        $activeIds = Warehouse::query()->whereIn('id', $ids)->where('is_active', true)
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if (count($activeIds) !== count($ids)) {
            throw new \RuntimeException('Site stock scope contains an unknown or inactive warehouse.');
        }

        return $ids;
    }

    public static function centralWarehouseId(): int
    {
        if (self::$reservationCentralId !== null) {
            return self::$reservationCentralId;
        }
        $warehouse = Warehouse::firstOrCreate(
            [
                'type' => 'central',
                'name' => 'انبار مرکزی',
            ],
            [
                'is_active' => true,
            ]
        );

        // Never keep an ID first resolved in a nested savepoint that may roll back.
        if (self::$reservationLevel !== null && self::$reservationLevel === DB::transactionLevel()
            && ! $warehouse->wasRecentlyCreated) {
            self::$reservationCentralId = (int) $warehouse->id;
        }

        return (int) $warehouse->id;
    }
}
