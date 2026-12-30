<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\ModelList;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\CrmProductSyncService;
use App\Services\DefaultProductDesignService;
use App\Services\ProductSearchService;
use App\Services\ProductVariantStructureService;
use App\Services\ReservationQueryService;
use App\Services\WarehouseStockService;
use App\Support\BundleFormPayload;
use App\Support\BundlePublication;
use App\Support\PermissionCatalog;
use App\Support\ProductThumbnail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ProductController extends Controller {
    use Concerns\ManagesProductBundles;

    public function index( Request $request, ProductSearchService $searchService ) {
        $categoryTree = $searchService->categoriesTree();

        return view('products.index', [
            'categoryTree' => $categoryTree,
        ]);
    }

    public function data( Request $request, ProductSearchService $searchService ) {
        $products = $searchService->products($request);

        // Keep catalog rows small: bundle recipes are fetched only when
        // their dedicated drawer is opened (never per catalog page).
        return response()->json([
            'data' => $products->getCollection()
                ->map(fn( $product ) => $searchService->productPayload($product))
                ->values(),
            'meta' => [
                'returned'    => $products->count(),
                'has_more'    => $products->hasMorePages(),
                'next_cursor' => optional($products->nextCursor())->encode(),
            ],
        ]);
    }

    /**
     * Read-only bill of materials for a single bundle, fetched by the detail drawer.
     * The recipe may have thousands of rows: never load it into the product list.
     */
    public function bundleComponents(Product $product, Request $request)
    {
        abort_unless((bool) $product->is_bundle, 404);

        $validated = $request->validate([
            'cursor' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:80'],
            'q' => ['nullable', 'string', 'max:80'],
        ]);
        $cursor = (int) ($validated['cursor'] ?? 0);
        $limit = (int) ($validated['limit'] ?? 60);
        $term = trim((string) ($validated['q'] ?? ''));

        // Recipes are defined for the single selling variant of a bundle.
        $sellingVariantId = (int) $product->variants()->orderBy('id')->value('id');
        $query = \Illuminate\Support\Facades\DB::table('product_bundle_components as c')
            ->join('product_variants as v', 'v.id', '=', 'c.component_variant_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('c.bundle_variant_id', $sellingVariantId)
            ->where('c.quantity', '>', 0);

        if (mb_strlen($term) >= 2) {
            $like = '%' . addcslashes($term, '%_\\') . '%';
            $query->where(function ($q) use ($like) {
                $q->where('p.name', 'like', $like)
                    ->orWhere('v.variant_name', 'like', $like)
                    ->orWhere('v.variant_code', 'like', $like);
            });
        }

        $total = null;
        if ($cursor === 0) {
            $stats = (clone $query)->selectRaw('COUNT(*) as rows_count, COALESCE(SUM(c.quantity), 0) as units_count')->first();
            $total = ['items' => (int) $stats->rows_count, 'units' => (int) $stats->units_count];
        }

        $rows = $query->where('c.id', '>', $cursor)
            ->orderBy('c.id')->limit($limit + 1)
            ->get([
                'c.id as cursor_id', 'v.id as variant_id', 'p.id as product_id',
                'p.name as product_name', 'p.code as product_code',
                'v.variant_name', 'v.variant_code', 'c.quantity as quantity_per_bundle',
            ]);
        $hasMore = $rows->count() > $limit;
        $page = $rows->take($limit);
        $next = $hasMore ? (int) $page->last()->cursor_id : null;

        return response()->json([
            'product' => [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'short_code' => (string) ($product->short_barcode ?: $product->code ?: $product->sku ?: ''),
                'stock_mode' => (string) ($product->bundle_stock_mode ?: 'physical'),
            ],
            'data' => $page->map(static fn ($row) => [
                'product_id' => (int) $row->product_id,
                'variant_id' => (int) $row->variant_id,
                'product_name' => (string) $row->product_name,
                'product_code' => (string) ($row->product_code ?? ''),
                'variant_name' => (string) ($row->variant_name ?? ''),
                'variant_code' => (string) ($row->variant_code ?? ''),
                'quantity_per_bundle' => (int) $row->quantity_per_bundle,
            ])->values(),
            'meta' => [
                'returned' => $page->count(),
                'has_more' => $hasMore,
                'next_cursor' => $next,
                'total' => $total,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function variants( Product $product, Request $request, ProductSearchService $searchService ) {
        $variants = $searchService->variants($product, $request);

        return response()->json([
            'product' => [
                'id'         => (int) $product->id,
                'name'       => (string) $product->name,
                'short_code' => $product->short_barcode ? : $product->code,
            ],
            'data'    => $variants->getCollection()
                ->map(fn( $variant ) => $searchService->variantPayload($variant))
                ->values(),
            'meta'    => [
                'returned'    => $variants->count(),
                'has_more'    => $variants->hasMorePages(),
                'next_cursor' => optional($variants->nextCursor())->encode(),
            ],
        ]);
    }

    public function warehouseStock( Product $product, Request $request, ReservationQueryService $reservationQuantities ) {
        $variantId = $request->filled('variant_id') ? (int) $request->input('variant_id') : null;
        $limit     = min(50, max(1, (int) $request->integer('limit', 30)));
        $cursor    = max(0, (int) $request->integer('cursor', 0));
        $search    = trim((string) $request->query('q', ''));

        $allVariantsQuery = $product->variants()
            ->select([
                'id',
                'product_id',
                'variant_name',
                'variety_name',
                'variant_code',
                'variety_code',
                'stock',
                'reserved',
            ])
            ->orderBy('variant_code')
            ->orderBy('id');

        if ( $variantId ) {
            $allVariantsQuery->whereKey($variantId);
        }

        $allVariants = $allVariantsQuery->get();

        if ( $variantId && $allVariants->isEmpty() ) {
            throw ValidationException::withMessages([
                'variant_id' => 'تنوع انتخاب‌شده متعلق به این کالا نیست.',
            ]);
        }

        $allVariantIds      = $allVariants->pluck('id')
            ->map(fn( $id ) => (int) $id)
            ->values();
        $hasVariants        = $allVariantIds->isNotEmpty();
        $centralWarehouseId = WarehouseStockService::centralWarehouseId();

        $stockTotals = WarehouseStock::query()
            ->where('product_id', $product->id)
            ->when($hasVariants, fn( $query ) => $query->whereIn('product_variant_id', $allVariantIds))
            ->when(!$hasVariants, fn( $query ) => $query->whereNull('product_variant_id'))
            ->selectRaw('COALESCE(product_variant_id, 0) as variant_key')
            ->selectRaw('SUM(quantity) as available_quantity')
            ->groupBy('variant_key')
            ->pluck('available_quantity', 'variant_key')
            ->map(fn( $quantity ) => (int) $quantity);

        $reservedTotalByVariant = $hasVariants
            ? $reservationQuantities->quantitiesByVariant((int) $product->id, $allVariantIds->all())
            : collect();

        $summaryAvailable = (int) $stockTotals->sum();
        $summaryReserved  = (int) $reservedTotalByVariant->sum();
        $summaryTotal     = $summaryAvailable + $summaryReserved;

        $warehousesCount = app(\App\Services\ProductWarehouseStockOverview::class)->groups()->count();

        $productPayload = [
            'id'              => (int) $product->id,
            'title'           => (string) $product->name,
            'code'            => (string) ( $product->short_barcode ? : ( $product->code ? : '—' ) ),
            'is_variant_mode' => $hasVariants,
        ];

        $summaryPayload = [
            'total_quantity'         => $summaryTotal,
            'reserved_quantity'      => $summaryReserved,
            'available_quantity'     => $summaryAvailable,
            'warehouses_count'       => $warehousesCount,
            'variants_count'         => $allVariantIds->count(),
            'reservation_allocation' => $hasVariants ? 'central_warehouse' : 'none',
        ];

        if ( !$hasVariants ) {
            $rows = $this->warehouseStockRows($product, collect(), $reservedTotalByVariant, $centralWarehouseId, false);

            return response()->json([
                'product_id'      => (int) $product->id,
                'variant_id'      => null,
                'title'           => $product->name,
                'is_variant_mode' => false,
                'rows'            => $rows->values(),
                'product'         => $productPayload,
                'summary'         => $summaryPayload,
                'variants'        => [],
                'meta'            => [ 'has_more' => false, 'next_cursor' => null, 'limit' => $limit ],
            ]);
        }

        $filteredVariants = $allVariants;
        if ( $search !== '' ) {
            $normalized       = ProductSearchService::normalize($search);
            $filteredVariants = $allVariants->filter(function ( ProductVariant $variant ) use ( $normalized ) {
                $haystack = ProductSearchService::normalize(implode(' ', [
                    $variant->variant_name,
                    $variant->variety_name,
                    $variant->variant_code,
                    $variant->variety_code,
                    $variant->sku,
                    $variant->barcode,
                ]));

                return str_contains($haystack, $normalized);
            })
                ->values();
        }

        $pagedVariants = $filteredVariants->slice($cursor, $limit)
            ->values();
        $rows          = $this->warehouseStockRows($product, $pagedVariants->pluck('id')
            ->map(fn( $id ) => (int) $id), $reservedTotalByVariant, $centralWarehouseId, true);
        $variantMeta   = $pagedVariants->keyBy('id');
        $rows          = $rows->map(function ( $row ) use ( $variantMeta ) {
            $variant              = $variantMeta->get((int) $row['variant_id']);
            $row['variant_title'] = $variant ? $this->variantDisplayTitle($variant) : null;
            $row['display_code']  = $variant ? (string) ( $variant->variant_code ? : ( $variant->variety_code ? : '—' ) ) : null;

            return $row;
        });
        $rowsByVariant = $rows->groupBy('variant_id');

        $variantsPayload = $pagedVariants->map(function ( ProductVariant $variant ) use ( $rowsByVariant, $reservedTotalByVariant, $stockTotals ) {
            $variantId = (int) $variant->id;
            $available = (int) ( $stockTotals[$variantId] ?? 0 );
            $reserved  = (int) ( $reservedTotalByVariant[$variantId] ?? 0 );
            $total     = $available + $reserved;

            return [
                'id'         => $variantId,
                'title'      => $this->variantDisplayTitle($variant),
                'code'       => (string) ( $variant->variant_code ? : ( $variant->variety_code ? : '—' ) ),
                'sku'        => $variant->sku,
                'barcode'    => $variant->barcode,
                'summary'    => [
                    'total_quantity'     => $total,
                    'reserved_quantity'  => $reserved,
                    'available_quantity' => $available,
                ],
                'warehouses' => ( $rowsByVariant->get($variantId, collect()) )->map(fn( $row ) => [
                    'id'                 => (int) $row['warehouse_id'],
                    'name'               => (string) $row['warehouse_name'],
                    'total_quantity'     => (int) $row['total_quantity'],
                    'reserved_quantity'  => (int) $row['reserved_quantity'],
                    'available_quantity' => (int) $row['available_quantity'],
                    'has_warning'        => (bool) $row['has_over_reserved_warning'],
                    'children'           => $row['children'],
                ])
                    ->values(),
            ];
        })
            ->values();

        $selectedVariant = $variantId ? $allVariants->first() : null;
        $nextCursor      = $cursor + $limit;
        $hasMore         = $nextCursor < $filteredVariants->count();

        return response()->json([
            'product_id'      => (int) $product->id,
            'variant_id'      => $variantId,
            'title'           => $selectedVariant ? $product->name . ' / ' . $this->variantDisplayTitle($selectedVariant) : $product->name,
            'is_variant_mode' => (bool) $selectedVariant,
            'rows'            => $rows->values(),
            'product'         => $productPayload,
            'summary'         => $summaryPayload,
            'variants'        => $variantsPayload,
            'meta'            => [
                'has_more'                => $hasMore,
                'next_cursor'             => $hasMore ? $nextCursor : null,
                'limit'                   => $limit,
                'filtered_variants_count' => $filteredVariants->count(),
            ],
        ]);
    }

    private function warehouseStockRows( Product $product, $variantIds, $reservedTotalByVariant, int $centralWarehouseId, bool $hasVariants ) {
        return app(\App\Services\ProductWarehouseStockOverview::class)->rows(
            $product, collect($variantIds)->map(fn ($id) => (int) $id)->filter()->values(),
            collect($reservedTotalByVariant), $centralWarehouseId, $hasVariants,
        );
    }

    public function create() {
        $categories = Category::query()
            ->orderBy('name')
            ->get();

        $modelLists = ModelList::query()
            ->whereNotNull('code')
            ->where('code', '<>', '')
            ->orderBy('brand')
            ->orderBy('model_name')
            ->get([ 'id', 'brand', 'model_name', 'code' ]);

        $previewSeq4 = $this->peekNextProductSeq4();

        return view('products.create', compact('categories', 'modelLists', 'previewSeq4'));
    }

    private function variantDisplayTitle( ProductVariant $variant ): string {
        return (string) ( $variant->variant_name ? : ( $variant->variant_code ? : 'تنوع اصلی' ) );
    }

    private function isCentralWarehouse( Warehouse $warehouse ): bool {
        return $warehouse->type === 'central' || $warehouse->name === 'انبار مرکزی';
    }

    private function peekNextProductSeq4(): string {
        $next = $this->nextProductSeqNumber(false);
        if ( $next > 9999 ) {
            $next = 9999;
        }

        return str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function store( Request $request ) {
        BundleFormPayload::merge($request, ['components']);
        $isBundle = $request->input('product_type', 'regular') === 'bundle';
        $data = $request->validate([
            'product_type' => ['nullable', Rule::in(['regular', 'bundle'])],
            'bundle_stock_mode' => ['nullable', Rule::in(['automatic', 'physical'])],
            'bundle_quantity_mode' => ['nullable', Rule::in(['shared'])],
            'bundle_discount_type' => [$isBundle ? 'required' : 'nullable', Rule::in(['percent', 'final'])],
            'bundle_discount_value' => [$isBundle ? 'required' : 'nullable', 'integer', 'min:0', 'max:999999999999'],
            'bundle_shared_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            ...BundleFormPayload::componentRules($isBundle),
            'category_id' => [ 'required', 'exists:categories,id' ],
            'name'        => [ 'required', 'string', 'max:255' ],
            'image'       => [ 'nullable', 'image', 'max:4096' ],

            'use_models'        => [ 'nullable' ],
            'use_designs'       => [ 'nullable' ],
            'model_brand_group' => [ 'nullable', 'string', 'max:100' ],

            'model_list_ids'   => [ 'nullable', 'array' ],
            'model_list_ids.*' => [ 'integer', 'exists:model_lists,id' ],

            'design_count'   => [ 'nullable', 'integer', 'min:1', 'max:99' ],
            'design_notes'   => [ 'nullable', 'array' ],
            'design_notes.*' => [ 'nullable', 'string', 'max:120' ],

            'buy_price'   => [ 'nullable', 'integer', 'min:0' ],
            'sell_price'  => [ 'nullable', 'integer', 'min:0' ],
            'is_sellable' => [ 'nullable', 'boolean' ],
        ]);

        // The single bundle stock quantity allocates (packs × units per pack) for each variant.
        // Component counts are explicitly chosen by the administrator.
        $isShared = $isBundle && ($data['bundle_stock_mode'] ?? 'automatic') === 'automatic';
        $publication = $isShared ? BundlePublication::attributes($request) : [];
        if ($isShared) {
            if (!isset($data['bundle_shared_quantity'])) {
                throw ValidationException::withMessages(['bundle_shared_quantity' => 'تعداد قابل عرضه بسته را وارد کنید (صفر نیز مجاز است).']);
            }
            if (!$request->boolean('is_sellable', true)) {
                abort_unless(PermissionCatalog::userHasPermission($request->user(), 'products.change_status'), 403);
            }
            if (collect($data['components'])->contains(fn ($row) =>
                (int) $row['quantity'] * (int) $data['bundle_shared_quantity'] > 1000000)) {
                throw ValidationException::withMessages(['bundle_shared_quantity' => 'موجودی اختصاصی یک قطعه بیشتر از حد مجاز است؛ تعداد بسته یا تعداد آن قطعه را کاهش دهید.']);
            }
            if ((int) $data['bundle_shared_quantity'] > 0 && !PermissionCatalog::userHasPermission($request->user(), 'inventory.adjust')) {
                throw ValidationException::withMessages(['components' => 'برای اختصاص موجودی به بسته، دسترسی اصلاح موجودی انبار لازم است.']);
            }
            unset($data['buy_price']); // A new automatic bundle has no recorded purchase cost.
        }

        // Never trust the browser's computed original/final prices. All discount math is server-side.
        if ($isBundle) {
            $pricing = app(\App\Services\BundleDiscountService::class)->quoteForComponents(
                $data['components'], $data['bundle_discount_type'], (int) $data['bundle_discount_value']
            );
            $data['sell_price'] = $pricing['final'];
        }

        $useModels  = $request->boolean('use_models');
        $useDesigns = $request->boolean('use_designs');

        if ($isBundle && ($useModels || $useDesigns || (!$isShared && !$request->boolean('is_sellable', true)))) {
            throw ValidationException::withMessages([
                'product_type' => 'بسته باید یک تنوع اصلی، بدون مدل‌لیست و طرح‌بندی داشته باشد. بسته فیزیکی باید فعال باشد.',
            ]);
        }

        if ( $useModels && empty($data['model_brand_group']) ) {
            abort(422, 'برای مدل‌لیست: ابتدا گروه برند را انتخاب کنید.');
        }

        if ( $useModels && empty($data['model_list_ids']) ) {
            abort(422, 'برای مدل‌لیست: حداقل یک مدل انتخاب کنید.');
        }

        if ( $useDesigns && empty($data['design_count']) ) {
            abort(422, 'برای طرح‌بندی: تعداد طرح را وارد کنید.');
        }

        $designNotes = $this->normalizeDesignNotes($data['design_notes'] ?? []);

        $isSellable = $request->boolean('is_sellable', true);

        $imagePath = $this->storeProductImage($request);

        $createdBundleId = null;
        DB::transaction(function () use ( $data, $useModels, $useDesigns, $designNotes, $isSellable, $imagePath, $isBundle, &$createdBundleId, $request, $isShared, $publication ) {
            $category = Category::query()
                ->lockForUpdate()
                ->findOrFail($data['category_id']);

            $cat2 = $this->normalizeCategory2($category->code);
            if ( $cat2 === null ) {
                abort(422, 'کد دسته‌بندی باید ۲ رقمی باشد (00 تا 99).');
            }

            $seq4         = $this->nextProductSeq4();
            $productCode6 = $cat2 . $seq4;

            $product = Product::create([
                'category_id'   => $category->id,
                'name'          => trim($data['name']),
                'image_path'    => $imagePath,
                'sku'           => 'AUTO-' . now()->format('YmdHis') . '-' . random_int(100, 999),
                'code'          => $productCode6,
                'short_barcode' => $seq4,
                'stock'         => 0,
                'price'         => 0,
                'uniform_sale_price' => (int) ($data['sell_price'] ?? 0) > 0 ? (int) $data['sell_price'] : null,
                'is_sellable'   => $isSellable,
                'is_bundle'     => $isBundle,
                'bundle_stock_mode' => $isBundle ? ($data['bundle_stock_mode'] ?? 'automatic') : 'physical',
                ...$publication,
                'bundle_quantity_mode' => $isBundle ? 'shared' : 'custom',
                'bundle_discount_type' => $isBundle ? $data['bundle_discount_type'] : null,
                'bundle_discount_value' => $isBundle ? (int) $data['bundle_discount_value'] : null,
                'bundle_shared_remaining' => null, // Legacy allowance no longer drives stock; ledger owns protected allocations.
                'models'        => app(ProductVariantStructureService::class)->metadata($useModels, $data['model_list_ids'] ?? [], $useDesigns, $data['design_count'] ?? null, $designNotes->all()),
            ]);

            $sellPrice = (int) ( $data['sell_price'] ?? 0 );
            $buyPrice  = isset($data['buy_price']) ? (int) $data['buy_price'] : null;

            $models = collect();
            if ( $useModels ) {
                $ids = array_values(array_map('intval', $data['model_list_ids']));
                $map = ModelList::query()
                    ->whereIn('id', $ids)
                    ->get([ 'id', 'model_name', 'code' ])
                    ->keyBy('id');

                $models = collect($ids)
                    ->map(fn( $id ) => $map->get($id))
                    ->filter()
                    ->values();
            }

            if ( !$useModels && !$useDesigns ) {
                $variantCode = $this->buildVariantCode11($productCode6, '000', '00');

                $newVariant = ProductVariant::create([
                    'product_id'    => $product->id,
                    'model_list_id' => null,
                    'variant_name'  => $product->name,
                    'variety_name'  => '—',
                    'variety_code'  => '0000',
                    'variant_code'  => $variantCode,
                    'sell_price'    => $sellPrice,
                    'buy_price'     => $buyPrice,
                    'stock'         => 0,
                    'reserved'      => 0,
                ]);
                if ($isBundle) {
                    // A newly-created bundle must have one active, sale-enabled finished SKU.
                    $newVariant->forceFill(['is_active' => true, 'sales_enabled' => true])->save();
                    // One atomic transaction for product, selling variant and its approved recipe.
                    app(\App\Services\ProductBundleService::class)->defineRecipe(
                        (int) $newVariant->id, $data['components']
                    );
                    if ($isShared) {
                        $allocations = [];
                        foreach ($data['components'] as $component) {
                            $allocations[(int) $component['variant_id']] = (int) $data['bundle_shared_quantity'] * (int) $component['quantity'];
                        }
                        app(\App\Services\BundleComponentAllocationService::class)->setAllocations(
                            (int) $newVariant->id, $allocations
                        );
                        $this->auditManagementAction($product, (int) $request->user()->id, 'channels', 'تعیین کانال و زمان انتشار در ایجاد بسته');
                    }
                    $createdBundleId = (int) $product->id;
                }
            }

            if ( $useDesigns && !$useModels ) {
                $d = (int) $data['design_count'];

                for ( $i = 1; $i <= $d; $i ++ ) {
                    $design2     = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
                    $variantCode = $this->buildVariantCode11($productCode6, '000', $design2);

                    $designTitle = $this->designTitle($i, (string) ( $designNotes->get($i - 1) ?? '' ));

                    ProductVariant::create([
                        'product_id'    => $product->id,
                        'model_list_id' => null,
                        'variant_name'  => $product->name . ' ' . $designTitle,
                        'variety_name'  => $designTitle,
                        'variety_code'  => str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                        'variant_code'  => $variantCode,
                        'sell_price'    => $sellPrice,
                        'buy_price'     => $buyPrice,
                        'stock'         => 0,
                        'reserved'      => 0,
                    ]);
                }
            }

            if ( $useModels && !$useDesigns ) {
                foreach ( $models as $m ) {
                    $model3      = $this->normalizeModel3($m->code);
                    $variantCode = $this->buildVariantCode11($productCode6, $model3, '00');

                    ProductVariant::create([
                        'product_id'    => $product->id,
                        'model_list_id' => $m->id,
                        'variant_name'  => $product->name . ' ' . $m->model_name,
                        'variety_name'  => '—',
                        'variety_code'  => '0000',
                        'variant_code'  => $variantCode,
                        'sell_price'    => $sellPrice,
                        'buy_price'     => $buyPrice,
                        'stock'         => 0,
                        'reserved'      => 0,
                    ]);
                }
            }

            if ( $useModels && $useDesigns ) {
                $d = (int) $data['design_count'];

                foreach ( $models as $m ) {
                    $model3 = $this->normalizeModel3($m->code);

                    for ( $i = 1; $i <= $d; $i ++ ) {
                        $design2     = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
                        $variantCode = $this->buildVariantCode11($productCode6, $model3, $design2);

                        $designTitle = $this->designTitle($i, (string) ( $designNotes->get($i - 1) ?? '' ));

                        ProductVariant::create([
                            'product_id'    => $product->id,
                            'model_list_id' => $m->id,
                            'variant_name'  => $product->name . ' ' . $m->model_name . ' ' . $designTitle,
                            'variety_name'  => $designTitle,
                            'variety_code'  => str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                            'variant_code'  => $variantCode,
                            'sell_price'    => $sellPrice,
                            'buy_price'     => $buyPrice,
                            'stock'         => 0,
                            'reserved'      => 0,
                        ]);
                    }
                }
            }

            $this->recalcProductSummary($product);
        });

        if ($createdBundleId !== null) {
            return $this->savedBundle($createdBundleId, 'بسته ایجاد و اطلاعات آن با سایت همگام شد.',
                redirect()->route('products.edit', $createdBundleId));
        }

        return redirect()
            ->route('products.index')
            ->with('success', 'کالا و تنوع‌ها با موفقیت ساخته شدند.');
    }

    private const IMAGE_CACHE_BYTES = 512 * 1024;

    public function image(Product $product)
    {
        $rawPath = $this->resolveProductImagePath($product);

        abort_if($rawPath === null || $rawPath === '', 404);

        $isUrl = filter_var($rawPath, FILTER_VALIDATE_URL) !== false;
        $path = ltrim(rawurldecode((string) parse_url($rawPath, PHP_URL_PATH)), '/');
        $pattern = $isUrl ? '~(?:^|/)((?:uploads/)*products/([^/]+))$~D' : '~^((?:uploads/)*products/([^/]+))$~D';
        $isProductImage = preg_match($pattern, $path, $matches)
            && !in_array($matches[2], ['.', '..'], true)
            && !str_contains($matches[2], '\\')
            && !preg_match('/[\x00-\x1f]/', $matches[2]);
        $version = $product->imageVersion();
        $revalidate = ['Cache-Control' => 'private, no-cache, max-age=0'];
        $cacheHeaders = $isProductImage && request()->query('v') === $version
            ? ['Cache-Control' => 'private, max-age=300, must-revalidate', 'Vary' => 'Cookie']
            : $revalidate;
        $siteBase = rtrim((string) config('services.site.base_url'), '/');
        $arvanReference = false;
        $siteReference = false;

        if ($isUrl && $isProductImage) {
            $arvanBase = rtrim((string) config('filesystems.disks.arvan.url'), '/');
            $arvanReference = $arvanBase !== '' && str_starts_with($rawPath, $arvanBase . '/');
            $siteReference = $siteBase !== '' && str_starts_with($rawPath, $siteBase . '/uploads/');
            if (!$arvanReference && !$siteReference && $arvanBase === '') {
                try {
                    $arvanReference = explode('?', $rawPath, 2)[0] === Storage::disk('arvan')->url($matches[1]);
                } catch (\Throwable $exception) {
                    // A public external URL may still work when S3 is unavailable.
                }
            }
        }

        // If the stored value is already a full URL (e.g. synced from site CDN),
        // keep redirect behavior for external images outside our shared storage.
        if ($isUrl && !$arvanReference && !$siteReference) {
            return redirect($rawPath, 302, $revalidate);
        }

        $originalKey = $isProductImage ? $matches[1] : $path;
        $productKey = $isProductImage ? 'products/' . $matches[2] : $path;
        $arvanKeys = $isProductImage
            ? array_unique([$originalKey, $productKey, 'uploads/' . $productKey, 'uploads/uploads/' . $productKey])
            : [$path];
        $localKeys = $isProductImage
            ? array_unique([$originalKey, $productKey, 'uploads/' . $productKey, 'uploads/uploads/' . $productKey])
            : [$path];

        $ext  = strtolower(pathinfo($productKey, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
            'avif' => 'image/avif',
            default => 'image/jpeg',
        };
        $headers = ['Content-Type' => $mime] + $cacheHeaders;

        // One size-bounded slot per product and rendition. Keep version checks behind
        // normal route authorization and model binding, even on a cache hit.
        $thumbnail = $isProductImage && request()->query('thumb') === '1' && ProductThumbnail::supported();
        $slot = $isProductImage ? 'product-image:v1:'.($thumbnail ? 'thumb:' : '').$product->getKey() : null;
        $revision = hash('sha256', implode("\0", [$version, $siteBase,
            config('filesystems.disks.arvan.url'), config('filesystems.disks.arvan.bucket'),
            config('filesystems.disks.arvan.endpoint')]));

        // Try local public disk first for legacy/Inventory keys, then fall back
        // to ArvanCloud. Explicit Arvan URLs prefer the shared disk first.
        $diskOrder = $arvanReference
            ? ['arvan' => $arvanKeys, 'public' => $localKeys]
            : ['public' => $localKeys, 'arvan' => $arvanKeys];

        foreach ($diskOrder as $diskName => $keys) {
            if ($slot && $diskName === 'arvan') {
                if ($hit = $this->cachedProductImage($slot, $revision, $headers)) {
                    return $hit;
                }
            }
            try {
                $disk = Storage::disk($diskName);
                foreach ($keys as $key) {
                    // Reading a stream already checks existence. Only a redirect
                    // needs a separate remote HEAD; local stat is inexpensive.
                    if (($diskName === 'public' || ($arvanReference && !$thumbnail)) && !$disk->exists($key)) {
                        continue;
                    }
                    if ($diskName === 'arvan' && $arvanReference && !$thumbnail) {
                        $url = $disk->url($key);
                        $this->cacheProductImage($slot, $revision, ['redirect' => $url]);
                        return redirect($url, 302, $cacheHeaders);
                    }
                    $sourceRevision = $revision;
                    if ($diskName === 'public' && $thumbnail) {
                        $sourceRevision .= ':local:'.$key.':'.$disk->lastModified($key).':'.$disk->size($key);
                        if ($hit = $this->cachedProductImage($slot, $sourceRevision, $headers)) {
                            return $hit;
                        }
                    }
                    $stream = $disk->readStream($key);
                    if (is_resource($stream)) {
                        $readLimit = $thumbnail ? ProductThumbnail::MAX_INPUT_BYTES : self::IMAGE_CACHE_BYTES;
                        $prefix = stream_get_contents($stream, $readLimit + 1);
                        if ($prefix === false || $prefix === '') {
                            fclose($stream);
                            continue;
                        }
                        if (strlen($prefix) <= $readLimit && feof($stream)) {
                            fclose($stream);
                            $preview = $thumbnail ? ProductThumbnail::make($prefix) : null;
                            $bytes = $preview ?? $prefix;
                            $type = $preview !== null ? 'image/webp' : $mime;
                            if (($diskName === 'arvan' || $thumbnail) && strlen($bytes) <= self::IMAGE_CACHE_BYTES) {
                                $this->cacheProductImage($slot, $sourceRevision, ['bytes' => $bytes, 'type' => $type]);
                            }
                            return $this->productImageBytes($bytes, ['Content-Type' => $type] + $cacheHeaders);
                        }
                        return response()->stream(function () use ($stream, $prefix) {
                            try {
                                echo $prefix;
                                fpassthru($stream);
                            } finally {
                                fclose($stream);
                            }
                        }, 200, $headers);
                    }
                }
            } catch (\Throwable $exception) {
                // Try the next disk when a local or S3 read fails.
                continue;
            }
        }

        // Old Site files may not yet have been transferred to Arvan. Only
        // check the configured Site origin, never make a request to a URL
        // supplied by a product row. This is image lookup, not a sync API.
        if ($isProductImage && filter_var($siteBase, FILTER_VALIDATE_URL)) {
            $encodedName = rawurlencode($matches[2]);
            $urls = array_unique([
                $siteBase . '/uploads/products/' . $encodedName,
                $siteBase . '/uploads/uploads/products/' . $encodedName,
            ]);
            $lookupUnavailable = false;
            foreach ($urls as $url) {
                try {
                    $check = Http::withOptions(['allow_redirects' => false])
                        ->connectTimeout(1)->timeout(2)->head($url);
                    if ($check->successful() && str_starts_with(strtolower((string) $check->header('Content-Type')), 'image/')) {
                        $this->cacheProductImage($slot, $revision, ['redirect' => $url]);
                        return redirect($url, 302, $cacheHeaders);
                    }
                } catch (\Throwable $exception) {
                    $lookupUnavailable = true;
                }
            }
            if ($lookupUnavailable && !$isUrl) {
                return redirect($urls[0], 302, $revalidate);
            }
        }

        // Preserve an existing absolute URL when the shared disk cannot be
        // read locally (for example, a publicly readable CDN object).
        if ($isUrl) {
            return redirect($rawPath, 302, $revalidate);
        }

        abort(404);
    }

    private function cachedProductImage(string $slot, string $revision, array $headers)
    {
        try {
            $cached = Cache::store('file')->get($slot);
            if (($cached['revision'] ?? null) === $revision) {
                if (isset($cached['redirect'])) {
                    unset($headers['Content-Type']);
                    return redirect($cached['redirect'], 302, $headers);
                }
                if (isset($cached['bytes'], $cached['type'])) {
                    return $this->productImageBytes($cached['bytes'], ['Content-Type' => $cached['type']] + $headers);
                }
            }
        } catch (\Throwable) {
            // Private cache is optional. Fall through to the original source.
        }

        return null;
    }

    private function cacheProductImage(?string $slot, string $revision, array $value): void
    {
        if ($slot === null) {
            return;
        }

        try {
            Cache::store('file')->put($slot, ['revision' => $revision] + $value, 900);
        } catch (\Throwable) {
            // A full or unavailable cache must not take the catalog offline.
        }
    }

    private function productImageBytes(string $bytes, array $headers)
    {
        $response = response($bytes, 200, $headers)->setEtag(hash('sha256', $bytes));
        $response->isNotModified(request());

        return $response;
    }

    private function resolveProductImagePath( Product $product ): ?string {
        $imagePath = trim((string) ( $product->image_path ?? '' ));

        if ( $imagePath === '' ) {
            return null;
        }

        return $imagePath;
    }

    public function edit( Request $request, Product $product ) {
        $product->load([ 'variants.warehouseStocks.warehouse' ]);
        $product->setRelation('variants', app(ProductVariantStructureService::class)->validVariants($product));

        $categories = Category::orderBy('name')
            ->get();

        $modelListOptions = ModelList::query()
            ->orderBy('brand')
            ->orderBy('model_name')
            ->get([ 'id', 'brand', 'model_name', 'code' ]);

        $modelLists  = $modelListOptions;
        $previewSeq4 = $product->short_barcode ? : substr((string) $product->code, 2, 4);
        $returnTo    = $this->safeProductsReturnUrl($request->query('return_to'));

        return view('products.edit', compact('product', 'categories', 'modelListOptions', 'modelLists', 'previewSeq4', 'returnTo'));
    }

    public function update( Request $request, Product $product ) {
        $this->sanitizeUpdateVariants($request, $product);

        $request->merge([
            'category_id' => $request->has('category_id') ? $request->input('category_id') : $product->category_id,
            'name'        => $request->has('name') ? $request->input('name') : $product->name,
        ]);

        $data = $request->validate([
            'category_id'           => [ 'required', 'exists:categories,id' ],
            'name'                  => [ 'required', 'string', 'max:255' ],
            'remove_image'          => [ 'nullable', 'boolean' ],
            'generate_new_variants' => [ 'nullable', 'boolean' ],
            'use_models'            => [ 'nullable' ],
            'use_designs'           => [ 'nullable' ],
            'model_list_ids'        => [ 'nullable', 'array' ],
            'model_list_ids.*'      => [ 'integer', 'exists:model_lists,id' ],
            'design_count'          => [ 'nullable', 'integer', 'min:1', 'max:99' ],
            'design_notes'          => [ 'nullable', 'array' ],
            'design_notes.*'        => [ 'nullable', 'string', 'max:120' ],
            'buy_price'             => [ 'nullable', 'integer', 'min:0' ],
            'sell_price'            => [ 'nullable', 'integer', 'min:0' ],

            'variants'                 => [ 'nullable', 'array' ],
            'variants.*.id'            => [
                'nullable',
                'integer',
                Rule::exists('product_variants', 'id')
                    ->where('product_id', $product->id),
            ],
            'variants.*.variant_name'  => [ 'required', 'string', 'max:255' ],
            'variants.*.model_list_id' => [ 'nullable', 'integer', 'exists:model_lists,id' ],
            'variants.*.variety_name'  => [ 'required', 'string', 'max:255' ],
            'variants.*.variety_code'  => [ 'required', 'digits:4' ],
            'variants.*.sell_price'    => [ 'nullable', 'integer', 'min:0' ],
            'variants.*.buy_price'     => [ 'nullable', 'integer', 'min:0' ],
            'variants.*.is_active'     => [ 'nullable', 'boolean' ],
            'variants.*.variety_id'    => [ 'nullable', 'integer', 'min:1' ],
            'variant_site_ids'         => [ 'nullable', 'array' ],
            'variant_site_ids.*'       => [ 'nullable', 'integer', 'min:1' ],
        ], [
            'variants.*.id.exists'             => 'تنوع انتخاب‌شده متعلق به این کالا نیست.',
            'variants.*.variant_name.required' => 'اطلاعات یکی از ردیف‌های فعال تنوع ناقص است. لطفاً نام تنوع، عنوان طرح و کد تنوع را کامل کنید.',
            'variants.*.variety_name.required' => 'اطلاعات یکی از ردیف‌های فعال تنوع ناقص است. لطفاً نام تنوع، عنوان طرح و کد تنوع را کامل کنید.',
            'variants.*.variety_code.required' => 'اطلاعات یکی از ردیف‌های فعال تنوع ناقص است. لطفاً نام تنوع، عنوان طرح و کد تنوع را کامل کنید.',
            'variants.*.variety_code.digits'   => 'کد تنوع ردیف‌های فعال باید دقیقاً ۴ رقم باشد.',
            'variants.*.model_list_id.exists'  => 'مدل انتخاب‌شده برای یکی از تنوع‌های کالا معتبر نیست.',
        ]);

        $newImagePath = $this->storeProductImage($request);
        $removeImage  = $request->boolean('remove_image');

        DB::transaction(function () use ( $data, $request, $product, $newImagePath, $removeImage ) {
            $product = Product::query()
                ->lockForUpdate()
                ->findOrFail($product->id);

            $productUpdate = [
                'category_id' => (int) $data['category_id'],
                'name'        => $data['name'],
                'models'      => app(ProductVariantStructureService::class)->metadata(filter_var($data['use_models'] ?? false, FILTER_VALIDATE_BOOLEAN), $data['model_list_ids'] ?? [], filter_var($data['use_designs'] ?? false, FILTER_VALIDATE_BOOLEAN), $data['design_count'] ?? null, $this->normalizeDesignNotes($data['design_notes'] ?? [])
                    ->all()),
            ];

            if ( $newImagePath || $removeImage ) {
                $productUpdate['image_path'] = $newImagePath;
            }

            $product->update($productUpdate);

            $keepIds            = [];
            foreach ( ( $data['variants'] ?? [] ) as $v ) {
                $ignoreId = !empty($v['id']) ? (int) $v['id'] : null;

                $modelCode3  = '000';
                $modelListId = $v['model_list_id'] ?? null;

                if ( !empty($modelListId) ) {
                    $model      = ModelList::findOrFail($modelListId);
                    $modelCode3 = $this->normalizeModel3($model->code);
                }

                $design2 = substr((string) $v['variety_code'], - 2);
                if ( !preg_match('/^\d{2}$/', $design2) ) {
                    $design2 = '00';
                }

                $variant = null;

                if ( !empty($v['id']) ) {
                    $variant = ProductVariant::where('product_id', $product->id)
                        ->where('id', $v['id'])
                        ->first();
                }

                $sellPrice = array_key_exists('sell_price', $v) && $v['sell_price'] !== '' ? (int) $v['sell_price'] : (int) ( $variant?->sell_price ?? 0 );

                // Bundle selling price is managed only by the dedicated discount form.
                // The ordinary product-edit form must not overwrite the synced promotion.
                if ($product->is_bundle && $product->bundle_discount_type !== null && $variant) {
                    $sellPrice = (int) $variant->sell_price;
                }

                $buyPrice = $product->is_bundle && $product->bundle_stock_mode === 'automatic'
                    ? $variant?->buy_price
                    : (array_key_exists('buy_price', $v) && $v['buy_price'] !== '' ? (int) $v['buy_price'] : $variant?->buy_price);

                $variantCode = $variant?->variant_code ? : $this->buildVariantCode11((string) $product->code, $modelCode3, $design2, $ignoreId);

                $payload = [
                    'variant_name'  => $this->normalizeDesignTitle($v['variant_name']),
                    'model_list_id' => $modelListId,
                    'variety_name'  => $this->normalizeDesignTitle($v['variety_name']),
                    'variety_code'  => $v['variety_code'],
                    'variant_code'  => $variantCode,
                    'sell_price'    => $sellPrice,
                    'buy_price'     => $buyPrice,
                    'variety_id'    => isset($v['variety_id']) && $v['variety_id'] !== '' ? (int) $v['variety_id'] : null,
                ];

                if ( $variant ) {
                    $variant->update($payload);
                    $keepIds[] = $variant->id;
                }
                else {
                    $variant = ProductVariant::create(array_merge($payload, [
                        'product_id' => $product->id,
                        'reserved'   => 0,
                        'stock'      => 0,
                        'is_active'  => true,
                    ]));

                    $keepIds[] = $variant->id;
                }

            }

            $defaultDesignService = app(DefaultProductDesignService::class);
            $keepIds              = array_values(array_unique(array_merge($keepIds, $defaultDesignService->electricDefaultColorVariantIds($product))));

            // ویرایش ساختار کالا نباید هیچ تنوع واقعی را صرفاً به‌خاطر نبودن در request حذف کند.
            // حذف/غیرفعال‌سازی واقعی باید بعداً از مسیر صریح و کنترل‌شده انجام شود.
            $this->syncProductVariants($product, $data);
            foreach ( ( $data['variant_site_ids'] ?? [] ) as $variantId => $siteVariantId ) {
                if ( $siteVariantId === null || $siteVariantId === '' ) {
                    continue;
                }

                ProductVariant::where('product_id', $product->id)
                    ->where('id', (int) $variantId)
                    ->update([ 'variety_id' => (int) $siteVariantId ]);
            }

            $this->recalcProductSummary($product);
        });

        // Keep old files during the legacy-to-Arvan migration: Site or gallery
        // records can still reference them until reconciliation completes.

        $redirect = redirect()->to($this->safeProductsReturnUrl($request->input('return_to')));
        if ($product->is_bundle && $product->bundle_stock_mode === 'automatic') {
            return $this->savedBundle((int) $product->id, 'کالا بروزرسانی شد.', $redirect);
        }

        return $redirect->with('success', 'کالا بروزرسانی شد.');
    }

    private function syncProductVariants( Product $product, array $data ): void {
        $useModels  = filter_var($data['use_models'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $useDesigns = filter_var($data['use_designs'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $modelIds = $useModels ? collect($data['model_list_ids'] ?? [])
            ->map(fn( $id ) => (int) $id)
            ->filter()
            ->unique()
            ->values() : collect([ null ]);

        if ( $useModels && $modelIds->isEmpty() ) {
            return;
        }

        $modelsById = $useModels ? ModelList::query()
            ->whereIn('id', $modelIds->all())
            ->get([ 'id', 'model_name', 'code' ])
            ->keyBy('id') : collect();

        $designCount   = $useDesigns ? max(1, min(99, (int) ( $data['design_count'] ?? 1 ))) : 0;
        $designNotes   = $this->normalizeDesignNotes($data['design_notes'] ?? []);
        $designIndexes = $useDesigns ? range(1, $designCount) : [ 0 ];

        $defaultSellPrice = array_key_exists('sell_price', $data) && $data['sell_price'] !== null ? (int) $data['sell_price'] : 0;
        $defaultBuyPrice  = array_key_exists('buy_price', $data) && $data['buy_price'] !== null ? (int) $data['buy_price'] : null;

        foreach ( $modelIds as $modelId ) {
            $model = $modelId ? $modelsById->get($modelId) : null;
            if ( $useModels && !$model ) {
                continue;
            }

            $modelCode3 = $model ? $this->normalizeModel3($model->code) : '000';

            foreach ( $designIndexes as $designIndex ) {
                $design2     = $designIndex > 0 ? str_pad((string) $designIndex, 2, '0', STR_PAD_LEFT) : '00';
                $varietyCode = $designIndex > 0 ? str_pad((string) $designIndex, 4, '0', STR_PAD_LEFT) : '0000';
                $designTitle = $designIndex > 0 ? $this->designTitle($designIndex, (string) ( $designNotes->get($designIndex - 1) ?? '' )) : '—';

                $existingQuery = ProductVariant::query()
                    ->where('product_id', $product->id)
                    ->where('variety_code', $varietyCode)
                    ->whereNull('color_id');

                if ( $model ) {
                    $existingQuery->where('model_list_id', $model->id);
                }
                else {
                    $existingQuery->whereNull('model_list_id');
                }

                $variant     = $existingQuery->first();
                $variantCode = $variant?->variant_code ? : $this->buildVariantCode11((string) $product->code, $modelCode3, $design2, $variant?->id);

                $variantName = trim(collect([
                    $product->name,
                    $model?->model_name,
                    $designIndex > 0 ? $designTitle : null,
                ])
                    ->filter(fn( $part ) => trim((string) $part) !== '' && $part !== '—')
                    ->implode(' '));

                $payload = [
                    'variant_name'  => $variantName !== '' ? $variantName : $product->name,
                    'model_list_id' => $model?->id,
                    'variety_name'  => $designTitle,
                    'variety_code'  => $varietyCode,
                    'variant_code'  => $variantCode,
                ];

                if ( $variant ) {
                    $variant->update($payload);
                    continue;
                }

                ProductVariant::create(array_merge($payload, [
                    'product_id' => $product->id,
                    'is_active'  => true,
                    'sell_price' => $defaultSellPrice,
                    'buy_price'  => $defaultBuyPrice,
                    'stock'      => 0,
                    'reserved'   => 0,
                ]));
            }
        }
    }

    private function designTitle( int $index, string $note ): string {
        $title = $this->normalizeDesignTitle($note);

        return $title !== '' ? $title : ( 'طرح ' . $index );
    }

    private function normalizeDesignTitle( ?string $title ): string {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $title));
    }

    private function normalizeDesignNotes( array $notes ) {
        return collect($notes)
            ->map(fn( $note ) => $this->normalizeDesignTitle(is_scalar($note) ? (string) $note : ''))
            ->values();
    }

    private function sanitizeUpdateVariants( Request $request, Product $product ): void {
        if ( !$request->has('variants') ) {
            return;
        }

        $productVariantIds = $product->variants()
            ->pluck('id')
            ->map(fn( $id ) => (int) $id)
            ->all();
        $allowNewVariants  = $request->boolean('generate_new_variants');

        $cleanVariants = collect($request->input('variants', []))
            ->filter(function ( $variant ) use ( $productVariantIds, $allowNewVariants ) {
                if ( !is_array($variant) ) {
                    return false;
                }

                $isDeleted  = filter_var($variant['_delete'] ?? $variant['deleted'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $isTemplate = filter_var($variant['_template'] ?? $variant['is_template'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $isDisabled = filter_var($variant['_disabled'] ?? $variant['disabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

                if ( $isDeleted || $isTemplate || $isDisabled ) {
                    return false;
                }

                $variantId = $variant['id'] ?? null;
                $hasRealId = filled($variantId);

                if ( $hasRealId && !in_array((int) $variantId, $productVariantIds, true) ) {
                    return false;
                }

                $hasAnyValue = filled($variant['variant_name'] ?? null)
                               || filled($variant['variety_name'] ?? null)
                               || filled($variant['variety_code'] ?? null)
                               || filled($variant['variant_code'] ?? null)
                               || filled($variant['model_list_id'] ?? null)
                               || filled($variant['variety_id'] ?? null);

                $hasActiveFlag = array_key_exists('is_active', $variant) || array_key_exists('enabled', $variant);
                $isActive      = filter_var($variant['is_active'] ?? $variant['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

                if ( !$hasRealId && !$allowNewVariants ) {
                    return false;
                }

                if ( !$hasRealId && $hasActiveFlag && !$isActive ) {
                    return false;
                }

                return $hasRealId || ( $allowNewVariants && ( $hasAnyValue || $isActive ) );
            })
            ->map(function ( $variant ) {
                unset($variant['_delete'], $variant['deleted'], $variant['_template'], $variant['is_template'], $variant['_disabled'], $variant['disabled'], $variant['enabled'], $variant['stock']);

                foreach ( [ 'variant_name', 'variety_name', 'variety_code' ] as $field ) {
                    if ( array_key_exists($field, $variant) && is_scalar($variant[$field]) ) {
                        $variant[$field] = $this->normalizeDesignTitle((string) $variant[$field]);
                    }
                }

                return $variant;
            })
            ->values()
            ->all();

        $request->merge([
            'variants' => $cleanVariants,
        ]);
    }

    private function safeProductsReturnUrl( ?string $returnTo ): string {
        if ( !$returnTo ) {
            return route('products.index');
        }

        if ( str_starts_with($returnTo, '/') && !str_starts_with($returnTo, '//') ) {
            return $returnTo;
        }

        $appHost    = parse_url(config('app.url'), PHP_URL_HOST);
        $returnHost = parse_url($returnTo, PHP_URL_HOST);

        if ( $returnHost && $appHost && $returnHost === $appHost ) {
            return $returnTo;
        }

        if ( $returnHost && $returnHost === request()->getHost() ) {
            return $returnTo;
        }

        return route('products.index');
    }

    public function destroy( Product $product ) {
        $imagePath = $product->image_path;

        $product->delete();

        if ( $imagePath ) {
            Storage::disk('public')
                ->delete($imagePath);
        }

        return redirect()
            ->route('products.index')
            ->with('success', 'کالا حذف شد.');
    }

    public function priceList( Request $request ) {
        $query = Product::query()
            ->with('category');

        if ( $request->filled('q') ) {
            $q = trim((string) $request->q);
            $query->where(fn( $qq ) => $qq->where('name', 'like', "%{$q}%")
                ->orWhere('code', 'like', "%{$q}%")
                ->orWhere('short_barcode', 'like', "%{$q}%"));
        }

        if ( $request->filled('category_id') ) {
            $query->where('category_id', $request->category_id);
        }

        $products = $query->orderBy('name')
            ->paginate(50)
            ->withQueryString();

        return redirect()->route('admin.product-exports.index', request()->query());
    }

    public function syncCrm( CrmProductSyncService $service ) {
        $res = $service->sync();

        return redirect()
            ->route('products.index')
            ->with('success', "همگام‌سازی انجام شد. ایجاد: {$res['created']} | بروزرسانی: {$res['updated']} | خطا: {$res['failed']}");
    }

    private function storeProductImage( Request $request ): ?string {
        $file = $request->file('image');

        if ( !$file ) {
            return null;
        }

        if ( is_array($file) || !$file instanceof UploadedFile ) {
            throw ValidationException::withMessages([
                'image' => 'فایل عکس کالا معتبر نیست؛ لطفاً فقط یک تصویر انتخاب کنید.',
            ]);
        }

        if ( !$file->isValid() ) {
            throw ValidationException::withMessages([
                'image' => $this->productImageUploadErrorMessage($file->getError()),
            ]);
        }

        $filePath = $file->getRealPath() ? : $file->getPathname();

        if ( !is_string($filePath) || trim($filePath) === '' || !is_file($filePath) ) {
            throw ValidationException::withMessages([
                'image' => 'مسیر فایل آپلودشده خالی است؛ لطفاً عکس را دوباره انتخاب و ارسال کنید.',
            ]);
        }

        if ( ( $file->getSize() ? : 0 ) > 4096 * 1024 ) {
            throw ValidationException::withMessages([
                'image' => 'حجم عکس کالا نباید بیشتر از ۴ مگابایت باشد.',
            ]);
        }

        if ( @getimagesize($filePath) === false ) {
            throw ValidationException::withMessages([
                'image' => 'فایل انتخاب‌شده تصویر معتبر نیست.',
            ]);
        }

        $extension  = strtolower($file->guessExtension() ? : $file->getClientOriginalExtension() ? : 'jpg');
        $extension  = preg_replace('/[^a-z0-9]+/', '', $extension) ? : 'jpg';
        $filename   = now()->format('YmdHis') . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
        $storedPath = 'products/' . $filename;
        $stream     = @fopen($filePath, 'rb');

        if ( $stream === false ) {
            throw ValidationException::withMessages([
                'image' => 'خواندن فایل آپلودشده ناموفق بود؛ لطفاً عکس را دوباره انتخاب و ارسال کنید.',
            ]);
        }

        try {
            $stored = Storage::disk('arvan')
                ->put($storedPath, $stream);
        } finally {
            if ( is_resource($stream) ) {
                fclose($stream);
            }
        }

        if ( !$stored ) {
            throw ValidationException::withMessages([
                'image' => 'ذخیره عکس کالا ناموفق بود؛ لطفاً دوباره تلاش کنید.',
            ]);
        }

        return $storedPath;
    }

    private function productImageUploadErrorMessage( int $errorCode ): string {
        return match ( $errorCode ) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم عکس کالا بیش از حد مجاز سرور است؛ لطفاً عکس کوچک‌تری انتخاب کنید.',
            UPLOAD_ERR_PARTIAL                        => 'آپلود عکس کامل انجام نشد؛ لطفاً دوباره تلاش کنید.',
            UPLOAD_ERR_NO_FILE                        => 'هیچ عکسی برای کالا انتخاب نشده است.',
            UPLOAD_ERR_NO_TMP_DIR                     => 'پوشه موقت آپلود روی سرور در دسترس نیست.',
            UPLOAD_ERR_CANT_WRITE                     => 'امکان نوشتن فایل آپلودشده روی سرور وجود ندارد.',
            UPLOAD_ERR_EXTENSION                      => 'آپلود عکس توسط تنظیمات سرور متوقف شد.',
            default                                   => 'فایل عکس کالا معتبر نیست؛ لطفاً یک تصویر سالم با حجم حداکثر ۴ مگابایت انتخاب کنید.',
        };
    }

    private function recalcProductSummary( Product $product ): void {
        app(ProductVariantStructureService::class)->recalculateProductSummary($product);
    }

    private function normalizeCategory2( ?string $code ): ?string {
        $c = trim((string) ( $code ?? '' ));
        if ( $c === '' ) {
            return null;
        }
        if ( !preg_match('/^\d{2}$/', $c) ) {
            return null;
        }

        return $c;
    }

    private function normalizeModel3( ?string $code ): string {
        $c = preg_replace('/\D+/', '', (string) ( $code ?? '' ));
        $c = substr($c, 0, 3);

        return str_pad($c, 3, '0', STR_PAD_LEFT);
    }

    private function nextProductSeq4(): string {
        $next = $this->nextProductSeqNumber(true);
        if ( $next > 9999 ) {
            abort(422, 'حداکثر 9999 کالا پشتیبانی می‌شود (PPPP چهار رقمی است).');
        }

        return str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function nextProductSeqNumber( bool $lockProducts ): int {
        $productQuery = DB::table('products')
            ->selectRaw("MAX(CAST(COALESCE(NULLIF(short_barcode,''), SUBSTRING(code, 3, 4)) AS UNSIGNED)) as mx");

        if ( $lockProducts ) {
            $productQuery->lockForUpdate();
        }

        $productMax = (int) $productQuery->value('mx');

        $variantQuery = DB::table('product_variants')
            ->whereNotNull('variant_code')
            ->where('variant_code', '<>', '')
            ->selectRaw("MAX(CAST(SUBSTRING(variant_code, 3, 4) AS UNSIGNED)) as mx");

        if ( $lockProducts ) {
            $variantQuery->lockForUpdate();
        }

        $variantMax = (int) $variantQuery->value('mx');
        $next       = max($productMax, $variantMax) + 1;

        return max(1, $next);
    }

    private function buildVariantCode11( string $productCode6, string $model3, string $design2, ?int $ignoreId = null ): string {
        $code = $productCode6 . $model3 . $design2;

        $exists = ProductVariant::query()
            ->when($ignoreId, fn( $q ) => $q->where('id', '!=', $ignoreId))
            ->where('variant_code', $code)
            ->exists();

        if ( $exists ) {
            $existingVariant = ProductVariant::query()
                ->with('product:id,name,code')
                ->where('variant_code', $code)
                ->first();
            $productName     = $existingVariant?->product?->name ? : 'کالای دیگر';
            $productCode     = $existingVariant?->product?->code ? : '---';

            abort(422, "کد تنوع تکراری است: {$code}. این کد قبلاً برای «{$productName}» با کد کالا {$productCode} ثبت شده است؛ لطفاً دوباره ثبت را بزنید تا کد جدید ساخته شود.");
        }

        return $code;
    }
}
