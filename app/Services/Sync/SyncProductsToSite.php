<?php

namespace App\Services\Sync;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Site\Price as SitePrice;
use App\Models\Site\Product as SiteProduct;
use App\Models\WarehouseStock;
use App\Services\AutomaticBundleAvailabilityService;
use App\Services\WarehouseStockService;
use App\Services\BundleDiscountService;
use App\Support\BundlePublication;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SyncProductsToSite {
    private const CHUNK_SIZE = 200;

    private ?bool $siteHasBundleColumns = null;

    private const EMPTY_VARIANT_NAMES = [
        '—',
        '–',
        '-',
        'ــ',
        'بدون تنوع',
        'بدون مدل',
    ];

    /**
     * Executes one reconciliation cycle.
     *
     * Every execution compares the source data with the Site data and only writes
     * records whose synchronized fields are actually different.
     */
    public function syncAll(): array {
        $startedAt = CarbonImmutable::now();
        $cnyWatermark = $this->cnyWatermark();

        $stats = [
            'mode'              => 'full-diff',
            'started_at'        => $startedAt->toIso8601String(),
            'products_checked'  => 0,
            'products_created'  => 0,
            'products_updated'  => 0,
            'products_skipped'  => 0,
            'variants_checked'  => 0,
            'variants_created'  => 0,
            'variants_updated'  => 0,
            'variants_deleted'  => 0,
            'variants_skipped'  => 0,
            'variants_ignored'  => 0,
            'attributes_synced' => 0,
            'errors'            => 0,
        ];

        try {
            $this->syncProducts($stats);
            $this->recordCnyReconciliation($cnyWatermark);

            $stats['finished_at'] = CarbonImmutable::now()
                ->toIso8601String();

            return $stats;
        } catch ( Throwable $exception ) {
            $this->recordCnyReconciliation($cnyWatermark,null,true);
            $stats['errors'] ++;
            $stats['finished_at'] = CarbonImmutable::now()
                ->toIso8601String();

            Log::error('Direct Inventory -> Site product synchronization failed.', [
                'message'   => $exception->getMessage(),
                'exception' => $exception::class,
                'stats'     => $stats,
            ]);

            throw $exception;
        }
    }

    /** Reconcile one Inventory product and all its variants immediately after an admin action. */
    public function syncProduct(int $productId): array
    {
        $stats = [
            'products_checked' => 0, 'products_created' => 0, 'products_updated' => 0, 'products_skipped' => 0,
            'variants_checked' => 0, 'variants_created' => 0, 'variants_updated' => 0,
            'variants_deleted' => 0, 'variants_skipped' => 0, 'variants_ignored' => 0, 'attributes_synced' => 0,
        ];
        if (!Product::query()->whereKey($productId)->exists()) {
            throw new \InvalidArgumentException('Inventory product not found.');
        }
        $cnyWatermark=$this->cnyWatermark($productId);
        try {
            $this->syncProducts($stats, $productId);
            $this->recordCnyReconciliation($cnyWatermark,$productId);
            return $stats;
        } catch (Throwable $e) {
            $this->recordCnyReconciliation($cnyWatermark,$productId,true);
            throw $e;
        }
    }

    /**
     * Reconciles all products against the Site connection in chunks.
     */
    private function syncProducts( array &$stats, ?int $onlyProductId = null ): void {
        $handled = [];
        Product::query()
            ->when($onlyProductId !== null, fn ($q) => $q->whereKey($onlyProductId))
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, function ( EloquentCollection $products ) use ( &$stats, &$handled, $onlyProductId ): void {
                if ( $products->isEmpty() ) {
                    return;
                }

                $productIds = $products->pluck('id')
                    ->map(static fn( $id ): int => (int) $id)
                    ->values()
                    ->all();

                $siteProducts = SiteProduct::query()
                    ->whereIn('id', $productIds)
                    ->get()
                    ->keyBy('id');

                foreach ( $products as $sourceProduct ) {
                    $stats['products_checked'] ++;

                    if ($sourceProduct->isManagedBundle()) {
                        $handled[] = (int) $sourceProduct->id;
                        try {
                            $this->syncManagedBundle((int) $sourceProduct->id, $stats);
                        } catch (Throwable $e) {
                            if ($onlyProductId !== null) throw $e;
                            // One invalid kit cannot prevent the next reconciliation of the rest.
                            $stats['errors']++;
                            Log::warning('Bundle Site sync pending', ['product_id' => $sourceProduct->id, 'error' => $e->getMessage()]);
                        }
                    } else {
                        $this->reconcileProduct($sourceProduct, $siteProducts->get($sourceProduct->id), $stats);
                    }
                }
            });
        if ($onlyProductId === null || !$handled) $this->syncVariants($stats, $onlyProductId, $handled);
    }

    private function reconcileProduct(Product $source, ?SiteProduct $site, array &$stats): void
    {
        $data = $this->makeProductData($source);
        if ($site && $source->is_bundle && filled($site->image)) {
            // Existing bundle featured images are Site-owned; do not overwrite them
            // with the Inventory mirror on the next scheduled reconciliation.
            unset($data['image']);
        }
        if ($site && $source->isManagedBundle()) {
            // These are creation defaults. Keep the storefront's URL and merchandising on retries.
            unset($data['slug'], $data['lang'], $data['special'], $data['rounding_type'], $data['rounding_amount'], $data['unit']);
        }
        if ($site && !$this->productHasDifferences($site, $data)) {
            $stats['products_skipped']++;
            return;
        }
        $this->saveProduct($source, $site, $data);
        $stats[$site ? 'products_updated' : 'products_created']++;
    }

    /** Serialize with edits. Make the Site SKU, price, quota and start visible together. */
    private function syncManagedBundle(int $id, array &$stats): void
    {
        DB::transaction(function () use ($id, &$stats) {
            $source = Product::query()->lockForUpdate()->findOrFail($id);
            DB::connection('site')->transaction(function () use ($source, $id, &$stats) {
                $this->reconcileProduct($source, SiteProduct::query()->lockForUpdate()->find($id), $stats);
                $this->syncVariants($stats, $id);
                if ($source->isManagedBundle() && !$this->bundlePublicationMatches($source)) {
                    throw new \RuntimeException("Site did not confirm bundle {$id} publication, price and stock.");
                }
            });
        });
    }

    public function bundlePublicationMatches(Product $source, ?ProductVariant $variant = null, ?int $available = null): bool
    {
        $expected = BundlePublication::siteFields($source);
        $site = SiteProduct::query()->find($source->id, ['published', 'publish_date']);
        if (!$site || (bool) $site->published !== $expected['published']
            || $site->publish_date !== $expected['publish_date']) return false;
        if (!$expected['published']) return true;

        $variant ??= $source->variants()->sole();
        $available ??= app(AutomaticBundleAvailabilityService::class)->available((int) $variant->id);
        $price = $source->bundle_discount_type !== null && $source->bundle_discount_value !== null
            ? (int) $variant->sell_price : ($this->makePriceData($variant, $available, null)['price'] ?? 0);
        return $price > 0 && SitePrice::query()->whereKey($variant->id)
            ->where('product_id', $source->id)->where('price', $price)
            ->where('stock', $available)->exists();
    }

    /**
     * Reconciles every current variant. Stock is calculated from central warehouse rows,
     * so a stock mismatch is also fixed even when product_variants.updated_at did
     * not change.
     */
    private function syncVariants(array &$stats, ?int $onlyProductId = null, array $handled = []): void {
        ProductVariant::query()
            ->when($handled, fn ($q) => $q->whereIntegerNotInRaw('product_id', $handled))
            ->when($onlyProductId !== null, fn ($q) => $q->where('product_id', $onlyProductId))
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, function ( EloquentCollection $variants ) use ( &$stats ): void {
                if ( $variants->isEmpty() ) {
                    return;
                }

                $variantIds = $variants->pluck('id')
                    ->map(static fn( $id ): int => (int) $id)
                    ->values()
                    ->all();

                $productIds = $variants->pluck('product_id')
                    ->filter(static fn( $id ): bool => is_numeric($id) && (int) $id > 0)
                    ->map(static fn( $id ): int => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                $stockRows = $this->stockRowsForVariants($variantIds);

                $sitePrices = SitePrice::withTrashed()
                    ->whereIn('id', $variantIds)
                    ->get()
                    ->keyBy('id');

                $siteProducts = SiteProduct::query()
                    ->whereIn('id', $productIds)
                    ->get()
                    ->keyBy('id');

                $sourceProducts = Product::query()
                    ->whereIn('id', $productIds)
                    ->get()
                    ->keyBy('id');

                // We pass every variant name through the attribute reconciler so an
                // attribute mismatch can be repaired even when the price row itself
                // is already correct.
                $variantNames = [];

                foreach ( $variants as $variant ) {
                    $stats['variants_checked'] ++;

                    $variantId = (int) $variant->id;

                    /** @var SitePrice|null $sitePrice */
                    $sitePrice = $sitePrices->get($variantId);
                    $stockRow  = $stockRows->get($variantId);

                    $sourceTimestamp = $this->maxTimestamp($variant->updated_at, $stockRow?->stock_updated_at);

                    $sourceProduct = $sourceProducts->get((int) $variant->product_id);
                    $siteStock = $sourceProduct?->is_bundle && $sourceProduct->bundle_stock_mode === 'automatic'
                        ? app(AutomaticBundleAvailabilityService::class)->available($variantId)
                        : (int) ($stockRow?->total_stock ?? 0);
                    // Automatic kit discounts are sourced exclusively from Inventory and
                    // recomputed if an underlying component's normal price changes.
                    $bundleQuote = null;
                    if ($sourceProduct?->is_bundle && $sourceProduct->bundle_stock_mode === 'automatic'
                        && $sourceProduct->bundle_discount_value !== null && $sourceProduct->bundle_discount_type !== null) {
                        // A disabled component removes bundle availability, not its pricing snapshot.
                        $bundleQuote = app(BundleDiscountService::class)->quoteForBundle(
                            $variantId, (string) $sourceProduct->bundle_discount_type, (int) $sourceProduct->bundle_discount_value, false
                        );
                        // ProductVariant::saving enforces the parent's uniform price.
                        // Keep that lock aligned with the existing automatic quote before saving the SKU.
                        if ($sourceProduct->isManagedBundle() && $sourceProduct->uniform_sale_price !== null) {
                            $sourceProduct->uniform_sale_price = $bundleQuote['final'];
                        }
                        $sourceProduct->price = $bundleQuote['final'];
                        if ($sourceProduct->isDirty()) $sourceProduct->save();
                        if ((int) $variant->sell_price !== $bundleQuote['final']) {
                            $variant->forceFill(['sell_price' => $bundleQuote['final']])->save();
                        }
                    }
                    $priceData = $this->makePriceData($variant, $siteStock, $sourceTimestamp);
                    $priceData=$this->withSitePromotion($priceData,$sitePrice,$variant,$sourceProduct);
                    if ($priceData !== null && $bundleQuote !== null) {
                        $priceData['price'] = $bundleQuote['final'];
                        $priceData['regular_price'] = $bundleQuote['regular'];
                        $priceData['discount_price'] = $bundleQuote['final'];
                        $priceData['discount'] = $bundleQuote['savings'] > 0 ? max(1, $bundleQuote['discount_percent']) : 0;
                        // Bundle pricing is inventory-defined and does not inherit an expired
                        // ordinary product-sale timer from the variant.
                        $priceData['discount_expire_at'] = null;
                    }

                    if ( $priceData === null ) {
                        $variantNames[$variantId] = null;

                        if ( $sitePrice !== null && !$sitePrice->trashed() ) {
                            $sitePrice->delete();
                            $stats['variants_deleted'] ++;
                        }
                        else {
                            $stats['variants_ignored'] ++;
                        }

                        continue;
                    }

                    $variantNames[$variantId] = $priceData['variant_name'];

                    /** @var SiteProduct|null $siteProduct */
                    $siteProduct = $siteProducts->get((int) $variant->product_id);

                    if ( $siteProduct === null ) {
                        /** @var Product|null $sourceProduct */
                        $sourceProduct = $sourceProducts->get((int) $variant->product_id);

                        if ( $sourceProduct === null ) {
                            $stats['variants_ignored'] ++;
                            continue;
                        }

                        $siteProduct = $this->saveProduct($sourceProduct, null, $this->makeProductData($sourceProduct));

                        $siteProducts->put((int) $siteProduct->id, $siteProduct);
                        $stats['products_created'] ++;
                    }

                    $needsRestore = $sitePrice !== null && $sitePrice->trashed();
                    $hasDiff      = $sitePrice === null || $this->priceHasDifferences($sitePrice, $priceData);

                    if ( !$hasDiff && !$needsRestore ) {
                        $stats['variants_skipped'] ++;
                        continue;
                    }

                    $created   = $sitePrice === null;
                    $sitePrice = $this->savePrice($siteProduct, $sitePrice, $priceData);

                    $stats[$created ? 'variants_created' : 'variants_updated'] ++;
                }

                if ( $variantNames !== [] ) {
                    $stats['attributes_synced'] += $this->syncVariantNameAttributes($variantNames);
                }
            });
    }

    /**
     * Customer-visible ordinary stock comes exclusively from explicitly
     * authorized, active sellable warehouses (central only by default).
     *
     * @param array<int, int> $variantIds
     */
    private function stockRowsForVariants(array $variantIds): \Illuminate\Support\Collection
    {
        return WarehouseStock::query()
            ->whereIn('warehouse_id', WarehouseStockService::siteSellableWarehouseIds())
            ->whereIn('product_variant_id', $variantIds)
            ->groupBy('product_variant_id')
            ->select([
                'product_variant_id',
                DB::raw('SUM(quantity) as total_stock'),
                DB::raw('MAX(updated_at) as stock_updated_at'),
            ])
            ->get()
            ->keyBy('product_variant_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function makeProductData( Product $source ): array {
        $data = [
            'id'              => $source->id,
            'title'           => trim((string) $source->name),
            'product_code'    => $source->code,
            'image'           => $source->image_path,
            'type'            => 'physical',
            'price_type'      => 'multiple-price',
            'unit'            => 'عدد',
            'special'         => '0',
            'rounding_type'   => 'default',
            'rounding_amount' => 'default',
            'slug'            => (string) $source->id,
            'lang'            => 'fa',
            'updated_at'      => $this->dateTimeString($source->updated_at) ?? now()->toDateTimeString(),
        ];
        if ($source->is_bundle && ($source->bundle_stock_mode ?? 'physical') === 'automatic'
            && (!$this->siteSupportsBundleFields() || !DB::connection('site')->getSchemaBuilder()->hasColumn('products', 'bundle_stock_mode'))) {
            throw new \RuntimeException('Site products.bundle_stock_mode column is required before synchronizing automatic bundles.');
        }
        // Inventory can always unpublish an unsellable item. Keep Site-admin
        // publication control for otherwise sellable legacy/physical products.
        if (!$source->is_sellable) {
            $data['published'] = false;
        }
        if ($source->isManagedBundle()) {
            $data = array_replace($data, BundlePublication::siteFields($source));
        }
        if ($this->siteSupportsBundleFields()) {
            $data['is_bundle'] = (bool) $source->is_bundle;
            if (DB::connection('site')->getSchemaBuilder()->hasColumn('products', 'bundle_stock_mode')) {
                $data['bundle_stock_mode'] = $source->is_bundle ? ($source->bundle_stock_mode ?? 'physical') : 'physical';
            }
            $data['bundle_contents'] = $source->is_bundle
                ? json_encode($this->bundleContentsFor($source), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null;
        }
        return $data;
    }

    private function siteSupportsBundleFields(): bool {
        if ($this->siteHasBundleColumns === null) {
            $schema = DB::connection('site')->getSchemaBuilder();
            $this->siteHasBundleColumns = $schema->hasColumn('products', 'is_bundle')
                && $schema->hasColumn('products', 'bundle_contents');
        }
        return $this->siteHasBundleColumns;
    }

    /** Snapshot customer-visible component names/variants; no stock deduction on Site. */
    private function bundleContentsFor(Product $source): array {
        $bundleVariantId = ProductVariant::query()->where('product_id', $source->id)->value('id');
        if (!$bundleVariantId) return [];
        return DB::table('product_bundle_components as recipe')
            ->join('product_variants as variant', 'variant.id', '=', 'recipe.component_variant_id')
            ->join('products as component', 'component.id', '=', 'variant.product_id')
            ->where('recipe.bundle_variant_id', $bundleVariantId)
            ->orderBy('recipe.id')
            ->get(['component.name', 'variant.variant_name', 'variant.variant_code', 'recipe.quantity'])
            ->map(fn ($row) => [
                'name' => (string) $row->name,
                'variant' => (string) ($row->variant_name ?? ''),
                'code' => (string) ($row->variant_code ?? ''),
                'quantity' => (int) $row->quantity,
            ])->values()->all();
    }

    private function saveProduct( Product $source, ?SiteProduct $siteProduct, ?array $data = null ): SiteProduct {
        $siteProduct ??= new SiteProduct();
        $isNew       = !$siteProduct->exists;
        $data        ??= $this->makeProductData($source);

        $siteProduct->timestamps = false;
        $siteProduct->forceFill($data + [
                'created_at' => $isNew ? ( $this->dateTimeString($source->created_at) ?? now()->toDateTimeString() ) : $siteProduct->created_at,
            ]);
        $siteProduct->save();

        return $siteProduct;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function makePriceData( ProductVariant $variant, int $stock, CarbonInterface|string|null $sourceTimestamp ): ?array {
        $sellPrice     = (int) ( $variant->sell_price ?? 0 );
        $regularPrice  = (int) ( $variant->regular_price ?? $sellPrice );
        $discountPrice = (int) ( $variant->discount_price ?? 0 );
        $isActive      = (bool) ( $variant->is_active ?? true );
        $salesEnabled  = (bool) ( $variant->sales_enabled ?? true );

        if ( !$isActive || !$salesEnabled ) {
            $stock = 0;
        }

        $finalPrice = $this->calculateFinalPrice($sellPrice, $regularPrice, $discountPrice);

        if ( $finalPrice <= 0 ) {
            return null;
        }

        $variantCode = filled($variant->variant_code) ? trim((string) $variant->variant_code) : SitePrice::generateInventoryVariantCode((int) $variant->id);

        return [
            'id'                  => (int) $variant->id,
            'external_variant_id' => (string) $variant->id,
            'variant_code'        => $variantCode,
            'variant_name'        => $this->resolveVariantName($variant),
            'product_id'          => (int) $variant->product_id,
            'price'               => $finalPrice,
            'regular_price'       => $regularPrice,
            'discount'            => $this->calculateDiscount($sellPrice, $regularPrice, $discountPrice),
            'discount_price'      => $finalPrice,
            'stock'               => $stock,
            'discount_expire_at'  => $this->parseDate($variant->discount_expire_at ?? null),
            'updated_at'          => $sourceTimestamp ? CarbonImmutable::parse($sourceTimestamp)
                ->toDateTimeString() : now()->toDateTimeString(),
        ];
    }

    /** Preserve existing Inventory-owned discounts and ordinary Site promotions in one place. */
    private function withSitePromotion(?array $data,?SitePrice $sitePrice,ProductVariant $variant,?Product $sourceProduct): ?array
    {
        $hasInventoryDiscount=(int)($variant->discount_price??0)>0
            && (int)($variant->discount_price??0)<(int)($variant->regular_price??$variant->sell_price??0);
        $isAutomaticBundle=(bool)($sourceProduct?->is_bundle && $sourceProduct->bundle_stock_mode==='automatic');
        if ($data!==null && $sitePrice!==null && !$sitePrice->trashed() && !$isAutomaticBundle && !$hasInventoryDiscount) {
            return $this->preserveActiveSiteDiscount($sitePrice,$data);
        }
        return $data;
    }

    private function cnyWatermark(?int $productId=null): int
    {
        // Nothing to track on installations which have not yet applied the additive migration.
        if (!Schema::hasColumn('cny_price_revisions','site_sync_status')) return 0;
        return (int)DB::table('cny_price_revisions')->whereIn('site_sync_status',['pending','failed'])
            ->when($productId!==null,fn($q)=>$q->where('product_id',$productId))->max('id');
    }

    /** Observe the existing real Site write, not the enqueue marker. Never change Site pricing here. */
    private function recordCnyReconciliation(int $watermark,?int $productId=null,bool $failed=false): void
    {
        if (!$watermark) return;
        try {
            $query=DB::table('cny_price_revisions')->where('id','<=',$watermark)->whereIn('site_sync_status',['pending','failed'])
                ->when($productId!==null,fn($q)=>$q->where('product_id',$productId));
            if ($failed) { $query->update(['site_sync_status'=>'failed']); return; }
            $query->orderBy('id')->chunkById(100,function($revisions){
                foreach ($revisions as $revision) {
                    $product=Product::with('variants')->find($revision->product_id);
                    $newer=DB::table('cny_price_revisions')->where('product_id',$revision->product_id)->where('id','>',$revision->id)->exists();
                    if ($newer || !$product || (int)$product->price!==(int)$revision->new_price) {
                        $status='superseded';
                    } else {
                        $status=$this->verifyCnySitePrice($product,(int)$revision->new_price);
                    }
                    DB::table('cny_price_revisions')->where('id',$revision->id)->whereIn('site_sync_status',['pending','failed'])
                        ->update(['site_sync_status'=>$status,'site_synced_at'=>$status==='synced'?now():null]);
                }
            });
        } catch (Throwable $e) {
            // Reporting is ancillary. A verification failure cannot cause the original inventory write to be retried.
            Log::warning('CNY_SITE_VERIFICATION_FAILED',['exception'=>$e::class]);
            try {
                DB::table('cny_price_revisions')->where('id','<=',$watermark)->whereIn('site_sync_status',['pending','failed'])
                    ->when($productId!==null,fn($q)=>$q->where('product_id',$productId))->update(['site_sync_status'=>'failed']);
            } catch (Throwable) { /* Existing reconciliation will retry on the next heartbeat. */ }
        }
    }

    private function verifyCnySitePrice(Product $product,int $base): string
    {
        if ($product->is_bundle && $product->bundle_stock_mode==='automatic') return 'superseded';
        if ($product->variants->isEmpty()) return 'not_publishable';
        if (!SiteProduct::whereKey($product->id)->exists()) return 'failed';
        $sitePrices=SitePrice::withTrashed()->whereIn('id',$product->variants->pluck('id'))->get()->keyBy('id');
        $visible=0;
        foreach ($product->variants as $variant) {
            if ((int)$variant->sell_price!==$base) return 'superseded';
            $sitePrice=$sitePrices->get($variant->id);
            $data=$this->withSitePromotion($this->makePriceData($variant,0,null),$sitePrice,$variant,$product);
            if ($data===null) { if ($sitePrice && !$sitePrice->trashed()) return 'failed'; continue; }
            $visible++;
            if (!$sitePrice || $sitePrice->trashed() || (int)$sitePrice->product_id!==$product->id) return 'failed';
            foreach (['price','regular_price','discount_price','discount','discount_expire_at'] as $field) {
                if (!$this->valuesMatch($field,$sitePrice->getAttribute($field),$data[$field])) return 'failed';
            }
        }
        return $visible?'synced':'not_publishable';
    }

    /**
     * The Site can own an ordinary time-limited or indefinite promotion.
     * Preserve its absolute discounted amount (not the old percentage) while
     * refreshing the Inventory-controlled regular price.
     *
     * A discount is only applicable if it remains lower than the new regular
     * price. If the yuan price falls below it, use the cheaper regular price;
     * never increase the customer's charge to maintain a stale promotion.
     *
     * @param array<string, mixed> $desired
     * @return array<string, mixed>
     */
    private function preserveActiveSiteDiscount(SitePrice $sitePrice, array $desired): array
    {
        if (!$sitePrice->hasDiscount()) {
            return $desired;
        }

        $fixedDiscount = (int) ($sitePrice->discount_price ?? 0);
        $newRegular = (int) ($desired['regular_price'] ?? 0);
        if ($fixedDiscount <= 0 || $fixedDiscount >= $newRegular) {
            return $desired;
        }

        $desired['price'] = $fixedDiscount;
        $desired['discount_price'] = $fixedDiscount;
        $desired['discount'] = max(1, $this->calculateDiscount($newRegular, $newRegular, $fixedDiscount));
        $desired['discount_expire_at'] = $this->dateTimeString($sitePrice->discount_expire_at);

        return $desired;
    }

    private function savePrice( SiteProduct $siteProduct, ?SitePrice $sitePrice, array $data ): SitePrice {
        $sitePrice ??= new SitePrice();
        $isNew     = !$sitePrice->exists;

        $sitePrice->timestamps = false;
        $sitePrice->forceFill($data + [
                'created_at' => $isNew ? now()->toDateTimeString() : $sitePrice->created_at,
            ]);
        $sitePrice->product()
            ->associate($siteProduct);
        $sitePrice->save();

        if ( $sitePrice->trashed() ) {
            // restore() may touch updated_at, so restore and then put the source
            // timestamp back explicitly.
            $sitePrice->restore();
            $sitePrice->timestamps = false;
            $sitePrice->forceFill([
                'updated_at' => $data['updated_at'],
            ])
                ->save();
        }

        return $sitePrice;
    }

    /**
     * Compare only synchronized business fields. updated_at/created_at are not used
     * to decide whether a row is correct.
     *
     * @param array<string, mixed> $desired
     */
    private function productHasDifferences( SiteProduct $siteProduct, array $desired ): bool {
        $fields = [
            'id',
            'title',
            'product_code',
            'image',
            'type',
            'price_type',
            'unit',
            'special',
            'rounding_type',
            'rounding_amount',
            'slug',
            'lang',
        ];
        if (array_key_exists('published', $desired)) {
            $fields[] = 'published';
            if (array_key_exists('publish_date', $desired)) $fields[] = 'publish_date';
        }
        if (array_key_exists('is_bundle', $desired)) {
            $fields[] = 'is_bundle';
            if (array_key_exists('bundle_stock_mode', $desired)) $fields[] = 'bundle_stock_mode';
            $fields[] = 'bundle_contents';
        }

        foreach ( array_intersect($fields, array_keys($desired)) as $field ) {
            if ( !$this->valuesMatch($field, $siteProduct->getAttribute($field), $desired[$field] ?? null) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $desired
     */
    private function priceHasDifferences( SitePrice $sitePrice, array $desired ): bool {
        $fields = [
            'id',
            'external_variant_id',
            'variant_code',
            'variant_name',
            'product_id',
            'price',
            'regular_price',
            'discount',
            'discount_price',
            'stock',
            'discount_expire_at',
        ];

        foreach ( $fields as $field ) {
            if ( !$this->valuesMatch($field, $sitePrice->getAttribute($field), $desired[$field] ?? null) ) {
                return true;
            }
        }

        return false;
    }

    private function valuesMatch( string $field, mixed $actual, mixed $expected ): bool {
        if ( in_array($field, [
            'id',
            'product_id',
            'price',
            'regular_price',
            'discount',
            'discount_price',
            'stock',
        ], true) ) {
            return (int) $actual === (int) $expected;
        }

        if ( in_array($field, ['published', 'is_bundle'], true) ) {
            return (bool) $actual === (bool) $expected;
        }

        if ( in_array($field, ['discount_expire_at', 'publish_date'], true) ) {
            return $this->dateTimeString($actual) === $this->dateTimeString($expected);
        }

        if ( in_array($field, [ 'image', 'variant_name' ], true) ) {
            return $this->nullableString($actual) === $this->nullableString($expected);
        }

        return (string) ( $actual ?? '' ) === (string) ( $expected ?? '' );
    }

    private function nullableString( mixed $value ): ?string {
        if ( $value === null ) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function dateTimeString( mixed $value ): ?string {
        if ( $value === null || $value === '' ) {
            return null;
        }

        return CarbonImmutable::parse($value)
            ->toDateTimeString();
    }

    private function calculateDiscount( int $sellPrice, int $regularPrice, int $discountPrice ): int {
        if ( $regularPrice > 0 && $discountPrice > 0 && $discountPrice < $regularPrice ) {
            return (int) round(( ( $regularPrice - $discountPrice ) / $regularPrice ) * 100);
        }

        if ( $regularPrice > 0 && $sellPrice >= 0 && $sellPrice < $regularPrice ) {
            return (int) round(( ( $regularPrice - $sellPrice ) / $regularPrice ) * 100);
        }

        return 0;
    }

    private function calculateFinalPrice( int $sellPrice, int $regularPrice, int $discountPrice ): int {
        if ( $discountPrice > 0 && $discountPrice < $regularPrice ) {
            return $discountPrice;
        }

        return $sellPrice;
    }

    private function parseDate( mixed $date ): ?string {
        if ( blank($date) ) {
            return null;
        }

        return CarbonImmutable::parse($date)
            ->toDateTimeString();
    }

    private function resolveVariantName( ProductVariant $variant ): ?string {
        $variantName = $this->normalizeVariantName($variant->variant_name ?? null);
        $varietyName = $this->normalizeVariantName($variant->variety_name ?? null);

        if ( in_array($variantName, self::EMPTY_VARIANT_NAMES, true) ) {
            $variantName = null;
        }

        if ( in_array($varietyName, self::EMPTY_VARIANT_NAMES, true) ) {
            $varietyName = null;
        }

        if ( $variantName !== null && $varietyName !== null && $variantName !== $varietyName ) {
            return mb_substr($variantName . ' - ' . $varietyName, 0, 255);
        }

        return $variantName ?? $varietyName;
    }

    private function normalizeVariantName( mixed $name ): ?string {
        if ( !is_string($name) ) {
            return null;
        }

        $name = trim($name);

        return $name === '' ? null : $name;
    }

    /**
     * Synchronizes the "مدل" attribute used by Site prices.
     *
     * This method also removes an old attribute relation when the source variant no
     * longer has a model name.
     *
     * @param array<int, string|null> $variantNames [price_id => variant_name]
     */
    private function syncVariantNameAttributes( array $variantNames ): int {
        if ( $variantNames === [] ) {
            return 0;
        }

        $names = collect($variantNames)
            ->filter(static fn( $name ): bool => is_string($name) && trim($name) !== '')
            ->map(static fn( string $name ): string => trim($name))
            ->unique()
            ->values();

        $connection = DB::connection('site');
        $now        = now()->toDateTimeString();

        return $connection->transaction(function () use ( $connection, $variantNames, $names, $now ): int {
            $attributeGroup = $connection->table('attribute_groups')
                ->where('name', 'مدل')
                ->where('lang', app()->getLocale())
                ->first();

            // If there are no desired names and the group never existed, there is
            // nothing to reconcile.
            if ( $attributeGroup === null && $names->isEmpty() ) {
                return 0;
            }

            if ( $attributeGroup === null ) {
                $ordering = (int) $connection->table('attribute_groups')
                        ->max('ordering') + 1;

                $groupData = [
                    'name'       => 'مدل',
                    'type'       => 'select',
                    'lang'       => app()->getLocale(),
                    'ordering'   => $ordering,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if ( Schema::connection('site')
                    ->hasColumn('attribute_groups', 'deleted_at') ) {
                    $groupData['deleted_at'] = null;
                }

                $groupId = (int) $connection->table('attribute_groups')
                    ->insertGetId($groupData);
            }
            else {
                $groupId = (int) $attributeGroup->id;

                // Restore the group only when we actually need to attach names.
                if ( !$names->isEmpty()
                     && Schema::connection('site')
                         ->hasColumn('attribute_groups', 'deleted_at')
                     && $attributeGroup->deleted_at !== null ) {
                    $connection->table('attribute_groups')
                        ->where('id', $groupId)
                        ->update([
                            'deleted_at' => null,
                            'updated_at' => $now,
                        ]);
                }
            }

            $attributesByName = collect();

            if ( !$names->isEmpty() ) {
                $attributesByName = $connection->table('attributes')
                    ->where('attribute_group_id', $groupId)
                    ->whereIn('name', $names->all())
                    ->get([ 'id', 'name' ])
                    ->keyBy('name');

                foreach ( $names as $name ) {
                    if ( $attributesByName->has($name) ) {
                        continue;
                    }

                    $attributeId = (int) $connection->table('attributes')
                        ->insertGetId([
                            'attribute_group_id' => $groupId,
                            'name'               => $name,
                            'value'              => null,
                            'created_at'         => $now,
                            'updated_at'         => $now,
                        ]);

                    $attributesByName->put($name, (object) [
                        'id'   => $attributeId,
                        'name' => $name,
                    ]);
                }
            }

            $groupAttributeIds = $connection->table('attributes')
                ->where('attribute_group_id', $groupId)
                ->pluck('id')
                ->map(static fn( $id ): int => (int) $id)
                ->all();

            $priceIds = collect(array_keys($variantNames))
                ->map(static fn( $id ): int => (int) $id)
                ->values()
                ->all();

            $existingRelations = collect();

            if ( $groupAttributeIds !== [] && $priceIds !== [] ) {
                $existingRelations = $connection->table('attribute_price')
                    ->whereIn('price_id', $priceIds)
                    ->whereIn('attribute_id', $groupAttributeIds)
                    ->get([ 'price_id', 'attribute_id' ])
                    ->groupBy(static fn( $row ): int => (int) $row->price_id);
            }

            $synced = 0;

            foreach ( $variantNames as $priceId => $name ) {
                $priceId = (int) $priceId;

                $priceExists = $connection->table('prices')
                    ->where('id', $priceId)
                    ->whereNull('deleted_at')
                    ->exists();

                $normalizedName = is_string($name) ? trim($name) : '';
                $desiredAttrId  = null;

                if ( $normalizedName !== '' && $attributesByName->has($normalizedName) ) {
                    $desiredAttrId = (int) $attributesByName->get($normalizedName)->id;
                }

                $currentIds = $existingRelations->get($priceId, collect())
                    ->pluck('attribute_id')
                    ->map(static fn( $id ): int => (int) $id)
                    ->sort()
                    ->values()
                    ->all();

                $desiredIds = $priceExists && $desiredAttrId !== null ? [ $desiredAttrId ] : [];
                sort($desiredIds);

                if ( $currentIds === $desiredIds ) {
                    continue;
                }

                if ( $groupAttributeIds !== [] ) {
                    $connection->table('attribute_price')
                        ->where('price_id', $priceId)
                        ->whereIn('attribute_id', $groupAttributeIds)
                        ->delete();
                }

                if ( $priceExists && $desiredAttrId !== null ) {
                    $connection->table('attribute_price')
                        ->insert([
                            'attribute_id' => $desiredAttrId,
                            'price_id'     => $priceId,
                            'created_at'   => $now,
                            'updated_at'   => $now,
                        ]);
                }

                $synced ++;
            }

            return $synced;
        });
    }

    private function maxTimestamp( mixed ...$timestamps ): ?CarbonImmutable {
        $values = collect($timestamps)
            ->filter()
            ->map(static fn( $value ): CarbonImmutable => CarbonImmutable::parse($value));

        if ( $values->isEmpty() ) {
            return null;
        }

        /** @var CarbonImmutable $max */
        $max = $values->sortByDesc(static fn( CarbonImmutable $date ): int => $date->getTimestamp())
            ->first();

        return $max;
    }
}
