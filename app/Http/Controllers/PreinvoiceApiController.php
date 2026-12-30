<?php

namespace App\Http\Controllers;

use App\Http\Requests\PreinvoiceProductFinderRequest;
use App\Models\PreinvoiceDraftReservation;
use App\Models\PreinvoiceOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingMethod;
use App\Models\WarehouseStock;
use App\Services\PreinvoiceDraftReservationService;
use App\Services\PreinvoiceBundleStockService;
use App\Services\PreinvoiceProductFinderService;
use App\Services\WarehouseStockService;
use App\Services\InventoryCountFreezeService;
use App\Support\IranLocations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Support\ProductFinderSearchNormalizer;

class PreinvoiceApiController extends Controller
{
    public function __construct(
        private readonly PreinvoiceDraftReservationService $draftReservationService,
        private readonly PreinvoiceProductFinderService $productFinderService,
    ) {}

    public function productFinder(PreinvoiceProductFinderRequest $request)
    {
        return response()->json($this->productFinderService->search($request->validated()));
    }

    public function productFinderCategories(Request $request)
    {
        $data = $request->validate(['parent_id' => ['nullable', 'integer', 'exists:categories,id']]);

        return response()->json(['data' => $this->productFinderService->categories(isset($data['parent_id']) ? (int) $data['parent_id'] : null)]);
    }

    public function productModelList(Product $product)
    {
        abort_unless($product->allowsErpSales(), 404);
        app(InventoryCountFreezeService::class)->assertProduct((int) $product->id);
        $query = $product->variants()->with(['modelList', 'color'])->where('sell_price', '>', 0);
        if ($product->is_bundle && $product->bundle_stock_mode === 'automatic') {
            app(PreinvoiceBundleStockService::class)->constrainSalesVariants($query->getQuery());
        } else {
            // Central warehouse quantity already excludes reservations. Do not subtract them twice.
            $centralId = WarehouseStockService::centralWarehouseId();
            $query->active()->where('sales_enabled',true)->whereHas('warehouseStocks',fn($stock)=>$stock->where('quantity','>',0)->where(fn($source)=>$source->where('warehouse_id',$centralId)->orWhereHas('warehouse',fn($warehouse)=>$warehouse->where('type','showroom')->where('is_active',true)->whereNull('parent_id'))));
        }
        $variants = $query->orderBy('variant_name')->get();
        $models = $variants->map(function ($v) use ($product) {
            $name = trim((string) $v->modelList?->model_name);
            if ($name === '') {
                $name = trim(preg_replace('/^'.preg_quote($product->name, '/').'\s*/iu', '', $v->variant_name ?: $v->variety_name));
            }
            return ['brand' => trim((string) $v->modelList?->brand), 'name' => $name ?: 'تنوع اصلی'];
        })->unique(fn ($m) => mb_strtolower($m['brand'].'|'.$m['name']))->values();
        $structure = app(\App\Services\ProductVariantStructureService::class)->structure($product);
        $designs = $structure['uses_designs']
            ? $variants->pluck('variety_name')->map(fn ($name) => trim((string) $name))->filter()->unique()->values()
            : collect();
        return response()->json(['data' => ['id' => $product->id, 'name' => $product->name,
            'design_count' => $designs->count(), 'designs' => $designs,
            'models' => $models, 'colors' => $variants->map(fn ($v) => trim((string) $v->color?->name))->filter()->unique()->values()]])->header('Cache-Control', 'private, no-store');
    }

    public function products(Request $request)
    {
        $q = ProductFinderSearchNormalizer::normalize($request->query('q'));
        $isPureNumeric = $q !== '' && ctype_digit($q);

        $centralWarehouseId = WarehouseStockService::centralWarehouseId();
        $bundleStock = app(PreinvoiceBundleStockService::class);

        $products = Product::query()
            ->select(['id', 'name', 'is_bundle', 'sku', 'short_barcode', 'code', 'price'])
            ->forErpSales()
            ->tap(fn ($query) => app(InventoryCountFreezeService::class)->excludeBlockedProducts($query))
            ->whereHas('variants', fn ($q) => $bundleStock->constrainSalesVariants($q))
            ->when($q !== '', function ($query) use ($q, $isPureNumeric) {

                // ✅ اگر عدد وارد شد و طولش <= 4 یعنی PPPP
                if ($isPureNumeric && strlen($q) <= 4) {
                    $pppp = str_pad($q, 4, '0', STR_PAD_LEFT);
                    $query->where('short_barcode', $pppp);

                    return;
                }

                // ✅ اگر طولش 6 بود احتمالاً code محصول (CCPPPP) است
                if ($isPureNumeric && strlen($q) === 6) {
                    $query->where('code', $q);

                    return;
                }

                // ✅ سرچ عمومی روی محصول و تنوع‌ها
                $query->where(function ($qq) use ($q) {
                    $qq->where('name', 'like', "%{$q}%")
                        ->orWhere('short_barcode', 'like', "%{$q}%")
                        ->orWhere('code', 'like', "%{$q}%")
                        ->orWhere('sku', 'like', "%{$q}%")
                        ->orWhereHas('variants', function ($variantQuery) use ($q) {
                            $variantQuery->where('variant_name', 'like', "%{$q}%")
                                ->orWhere('variety_name', 'like', "%{$q}%")
                                ->orWhere('variety_code', 'like', "%{$q}%")
                                ->orWhere('variant_code', 'like', "%{$q}%");
                        });
                });
            })
            ->orderBy('name')
            ->limit(300)
            ->get();

        $stockByProductId = WarehouseStock::query()
            ->select('product_id', DB::raw('SUM(quantity) as quantity'))
            ->where('warehouse_id', $centralWarehouseId)
            ->whereIn('product_id', $products->pluck('id'))
            ->whereNotNull('product_variant_id')
            ->groupBy('product_id')
            ->pluck('quantity', 'product_id');

        $bundleParts = \App\Support\BundleContentsDisplay::forProducts(
            $products->filter(fn ($p) => (bool) $p->is_bundle)->pluck('id')->all()
        );
        $automaticBundleStocks = [];
        foreach ($products->filter(fn ($p) => (bool) $p->is_bundle) as $bundle) {
            $automaticBundleStocks[(int) $bundle->id] = $bundle->variants()
                ->active()->where('sales_enabled', true)->get()
                ->sum(fn ($variant) => $bundleStock->isAutomatic((int) $bundle->id, (int) $variant->id)
                    ? $bundleStock->free((int) $bundle->id, (int) $variant->id) : max(0, (int) $variant->stock));
        }
        $items = $products
            ->map(fn ($p) => [
                'id' => $p->id,
                'title' => $p->name,
                'is_bundle' => (bool) $p->is_bundle,
                'bundle_contents' => $bundleParts[(int) $p->id] ?? [],

                // ✅ در پیش‌فاکتور به‌جای sku بهتره همون PPPP نمایش داده بشه
                'sku' => $p->short_barcode ?: ($p->sku ?: ''),

                // اگر بعداً خواستی توی UI نشون بدی:
                'code' => $p->code,
                'short_barcode' => $p->short_barcode,

                'price' => (int) ($p->price ?? 0),
                'quantity' => (int) ($automaticBundleStocks[(int) $p->id] ?? $stockByProductId[(int) $p->id] ?? 0),
            ])
            ->values();

        return response()->json([
            'data' => [
                'products' => [
                    'data' => $items,
                    'last_page' => 1,
                ],
            ],
        ]);
    }

    public function product(Request $request, Product $product)
    {
        $includeUnavailable = $request->boolean('include_unavailable') && auth()->check();
        $editOrderUuid = trim((string) $request->query('preinvoice_uuid', ''));
        $currentPreinvoiceItemVariantIds = [];

        if ($editOrderUuid !== '' && auth()->check()) {
            $currentPreinvoiceItemVariantIds = PreinvoiceOrder::query()
                                                   ->where('uuid', $editOrderUuid)
                                                   ->whereHas('items', fn ($query) => $query->where('product_id', $product->id))
                                                   ->with(['items' => fn ($query) => $query
                                                       ->select(['id', 'preinvoice_order_id', 'product_id', 'variant_id'])
                                                       ->where('product_id', $product->id)])
                                                   ->first()?->items
                                                   ->pluck('variant_id')
                                                   ->filter()
                                                   ->map(fn ($id) => (int) $id)
                                                   ->unique()
                                                   ->values()
                                                   ->all() ?? [];
        }

        $channelBlocked = $product->isManagedBundle() && ! $product->allowsErpSales();
        abort_unless(($product->is_sellable && ! $channelBlocked) || ! empty($currentPreinvoiceItemVariantIds), 404);
        $countFreeze = app(InventoryCountFreezeService::class);
        $stocktakeBlocked = $countFreeze->blocked((int) $product->id);
        if ($stocktakeBlocked && empty($currentPreinvoiceItemVariantIds)) {
            throw ValidationException::withMessages(['stocktake' => $countFreeze->productMessage((int) $product->id)]);
        }

        $reservationToken = (string) $request->query('reservation_token', '');
        $reservedByVariant = $this->activeReservationQuantities($reservationToken);
        $showroomForVisibility=\App\Services\SalesWarehouseSource::showroomId();
        $reservedVariantIds = array_keys($reservedByVariant + ($showroomForVisibility ? $this->activeReservationQuantities($reservationToken,$showroomForVisibility) : []));

        $bundleStock = app(PreinvoiceBundleStockService::class);
        $applyVariantVisibility = function ($outerQuery) use ($bundleStock, $reservedVariantIds, $currentPreinvoiceItemVariantIds, $includeUnavailable, $channelBlocked) {
            if ($channelBlocked) {
                $outerQuery->whereIn('id', $currentPreinvoiceItemVariantIds);
                return;
            }
            if ($includeUnavailable) {
                return;
            }

            $outerQuery->where(function ($query) use ($bundleStock, $reservedVariantIds) {
                $query->where(function ($stockQuery) use ($bundleStock, $reservedVariantIds) {
                    $stockQuery->where(fn ($available) => $bundleStock->constrainSalesVariants($available));
                    if (! empty($reservedVariantIds)) {
                        $stockQuery->orWhereIn('id', $reservedVariantIds);
                    }
                });
            });

            if (! empty($currentPreinvoiceItemVariantIds)) {
                $outerQuery->orWhereIn('id', $currentPreinvoiceItemVariantIds);
            }
        };

        $hasAvailableOrReservedVariant = $product->variants()
            ->where($applyVariantVisibility)
            ->exists();

        abort_unless($hasAvailableOrReservedVariant, 404);

        $product->load(['variants' => fn ($q) => $q
            ->where($applyVariantVisibility)
            ->with('modelList')
            ->orderBy('variant_name')]);

        $centralWarehouseId = WarehouseStockService::centralWarehouseId();
        $centralStock = (int) WarehouseStock::query()
            ->where('warehouse_id', $centralWarehouseId)
            ->where('product_id', $product->id)
            ->value('quantity');

        $reservationToken = (string) $request->query('reservation_token', '');
        $reservedByVariant = $this->activeReservationQuantities($reservationToken);
        $showroomId = \App\Services\SalesWarehouseSource::showroomId();
        $showroomStocks = $showroomId ? WarehouseStock::where('warehouse_id',$showroomId)->where('product_id',$product->id)->pluck('quantity','product_variant_id') : collect();
        $showroomReserved = $showroomId ? $this->activeReservationQuantities($reservationToken,$showroomId) : [];
        if ($editOrderUuid !== '' && \App\Support\SalesWorkflow::enabled() && auth()->check()) {
            // A manager return keeps its official hold. Count only the creator's
            // unexpired stock for this document and never include another cart.
            $returnedId = PreinvoiceOrder::query()->where('uuid', $editOrderUuid)
                ->where('created_by', auth()->id())->where('sales_stage', 'returned')
                ->where('status', PreinvoiceOrder::STATUS_PENDING_FINANCE)
                ->whereNull('stock_released_at')->where('stock_frozen_until', '>', now())
                ->whereDoesntHave('invoice')->value('id');
            if ($returnedId) {
                $reservedByVariant = $showroomReserved = [];
                $holds = PreinvoiceDraftReservation::query()->where('preinvoice_order_id', $returnedId)
                    ->where('product_id', $product->id)->where('reservation_scope', 'official')
                    ->whereNull('released_at')->whereNull('release_reason')->whereNull('converted_at')
                    ->where('expires_at', '>', now())->get(['variant_id', 'source_warehouse_id', 'quantity']);
                foreach ($holds as $hold) {
                    $id = (int) $hold->variant_id;
                    if (!$hold->source_warehouse_id || (int) $hold->source_warehouse_id === $centralWarehouseId) {
                        $reservedByVariant[$id] = ($reservedByVariant[$id] ?? 0) + $hold->quantity;
                    } elseif ((int) $hold->source_warehouse_id === $showroomId) {
                        $showroomReserved[$id] = ($showroomReserved[$id] ?? 0) + $hold->quantity;
                    }
                }
            }
        }

        // The loaded relation already scopes variants to this product. Keep the
        // original service for bundle rules and request-driven site hold expiry.
        $centralStocks = $channelBlocked || $stocktakeBlocked || $product->is_bundle || config('services.request_driven_site_stock', false)
            ? null
            : $this->centralVariantStocks($product, $centralWarehouseId);
        $payload = [
            'id' => $product->id,
            'title' => $product->name,
            'stocktake_blocked' => $stocktakeBlocked,
            'stocktake_message' => $stocktakeBlocked ? $countFreeze->productMessage((int) $product->id) : null,
            'bundle_contents' => (bool) $product->is_bundle ? \App\Support\BundleContentsDisplay::fromProduct((int) $product->id) : [],

            // ✅ کد سریع 4 رقمی برای UI
            'sku' => $product->short_barcode ?: ($product->sku ?: ''),
            'short_barcode' => $product->short_barcode,
            'code' => $product->code,

            'price' => (int) ($product->price ?? 0),
            'quantity' => $channelBlocked || $stocktakeBlocked ? 0 : ((bool) $product->is_bundle && $product->bundle_stock_mode === 'automatic'
                ? $product->variants->sum(fn ($variant) => $bundleStock->free((int) $product->id, (int) $variant->id)) : $centralStock),

            'varieties' => $product->variants->map(function ($v) use ($product, $bundleStock, $centralStocks, $reservedByVariant, $currentPreinvoiceItemVariantIds, $stocktakeBlocked, $showroomId, $showroomStocks, $showroomReserved, $channelBlocked) {
                $isSellableVariant = ! $channelBlocked && ! $stocktakeBlocked && (bool) ($v->is_active ?? false) && (bool) ($v->sales_enabled ?? false);
                $freeStock = ! $isSellableVariant ? 0 : ($centralStocks === null
                    ? $bundleStock->free((int) $product->id, (int) $v->id)
                    : ($centralStocks[$v->id] ?? 0));
                $totalReservedIncludingCurrent = max(0, (int) ($v->reserved ?? 0));
                $currentTokenReserved = max(0, (int) ($reservedByVariant[(int) $v->id] ?? 0));
                $reservedByOthers = max(0, $totalReservedIncludingCurrent - $currentTokenReserved);
                $maxSelectableForCurrentForm = $isSellableVariant ? $freeStock + $currentTokenReserved : 0;
                $totalStock = $freeStock + $totalReservedIncludingCurrent;

                return [
                    'id' => $v->id,
                    'showroom_warehouse_id' => $showroomId,
                    'showroom_free_stock' => $isSellableVariant ? max(0,(int)($showroomStocks[$v->id] ?? 0)) : 0,
                    'showroom_reserved_for_form' => (int)($showroomReserved[$v->id] ?? 0),
                    'price' => (int) ($v->sell_price ?? 0),

                    // Backward-compatible fields used by existing JS.
                    'quantity' => $freeStock,
                    'reserved' => $totalReservedIncludingCurrent,
                    'sellable_stock' => $maxSelectableForCurrentForm,

                    // Explicit availability fields for reservation-aware UI labels.
                    'free_stock' => $freeStock,
                    'reserved_by_others' => $reservedByOthers,
                    'current_token_reserved' => $currentTokenReserved,
                    'max_selectable_for_current_form' => $maxSelectableForCurrentForm,
                    'total_reserved_including_current' => $totalReservedIncludingCurrent,
                    'total_stock' => $totalStock,

                    'is_current_preinvoice_item' => in_array((int) $v->id, $currentPreinvoiceItemVariantIds, true),
                    'is_active' => (bool) ($v->is_active ?? false),
                    'sales_enabled' => ! $channelBlocked && ! $stocktakeBlocked && (bool) ($v->sales_enabled ?? false),
                    'stocktake_blocked' => $stocktakeBlocked,
                    'variant_name' => (string) ($v->variant_name ?? ''),
                    'variety_name' => (string) ($v->variety_name ?? ''),
                    'variety_code' => (string) ($v->variety_code ?? ''),
                    'model_list_name' => (string) ($v->modelList?->model_name ?? ''),

                    // ✅ بارکد 11 رقمی تنوع (برای اسکن/نمایش آینده)
                    'barcode' => $v->variant_code,

                    // سازگار با JS قبلی
                    'attributes' => [
                        ['pivot' => ['value' => $v->variant_name]],
                    ],
                    'unique_attributes_key' => (string) $v->variant_name,
                ];
            })->values(),
        ];

        return response()->json(['data' => ['product' => $payload]]);
    }

    /** @return array<int, int>|null */
    private function centralVariantStocks(Product $product, int $warehouseId): ?array
    {
        $rows = WarehouseStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $product->id)
            ->whereIntegerInRaw('product_variant_id', $product->variants->modelKeys())
            ->toBase()->get(['product_variant_id', 'quantity']);

        $stock = [];
        foreach ($rows as $row) {
            $id = (int) $row->product_variant_id;
            if (isset($stock[$id])) {
                // Legacy duplicate rows must retain the original single-row lookup.
                return null;
            }
            $stock[$id] = max(0, (int) $row->quantity);
        }

        return $stock;
    }

    public function syncDraftReservation(Request $request)
    {
        abort_unless(auth()->check(), 403);

        $data = $request->validate([
            'reservation_token' => ['required', 'uuid'],
            'submission_token' => ['required', 'uuid', 'same:reservation_token'],
            'items' => ['present', 'array', 'max:500'],
            'preinvoice_uuid' => ['nullable', 'string', 'max:255'],
            'scope_product_ids' => ['nullable', 'array', 'max:50'],
            'scope_product_ids.*' => ['required', 'integer', 'min:1', 'distinct', 'exists:products,id'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id,is_sellable,1'],
            'items.*.variant_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('product_variants', 'id')->where(fn ($query) => $query->where('is_active', true)->where('sales_enabled', true)),
            ],
            'items.*.source_warehouse_id' => ['nullable','integer','exists:warehouses,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'is_in_person' => ['nullable', 'boolean'],
        ]);

        try {
            $payload = $this->draftReservationService->syncReservationRows(
                (string) $data['reservation_token'], (int) auth()->id(), $data['items'] ?? [],
                (bool) ($data['is_in_person'] ?? false), $data['preinvoice_uuid'] ?? null,
                $data['scope_product_ids'] ?? null,
            );
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $itemErrors = $errors['item_errors'] ?? [];
            $suggestedItems = $errors['suggested_items'] ?? [];
            unset($errors['item_errors'], $errors['suggested_items']);
            return response()->json([
                'ok' => false,
                'message' => collect($errors)->flatten()->first() ?: 'امکان همگام‌سازی وضعیت پیش‌نویس وجود ندارد.',
                'errors' => $errors,
                'item_errors' => $itemErrors,
                'suggested_items' => $suggestedItems,
                'stocktake_warning' => app(InventoryCountFreezeService::class)
                    ->salesWarning(array_column($data['items'] ?? [], 'product_id')),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'data' => $payload,
            'stocktake_warning' => app(InventoryCountFreezeService::class)
                ->salesWarning(array_column($data['items'] ?? [], 'product_id')),
        ]);
    }

    public function releaseDraftReservation(Request $request)
    {
        abort_unless(auth()->check(), 403);

        $data = $request->validate([
            'reservation_token' => ['required', 'uuid'],
        ]);

        $token = (string) $data['reservation_token'];
        $userId = (int) auth()->id();
        $savedDraftOwnsToken = PreinvoiceOrder::query()
            ->where('draft_token', $token)
            ->where('created_by', $userId)
            ->where('status', PreinvoiceOrder::STATUS_DRAFT)
            ->whereDoesntHave('invoice')
            ->exists();if ($savedDraftOwnsToken) {
                return response()->json([
                    'ok' => true,
                    'data' => [
                        'released' => [],
                        'retained_for_draft' => true,
                    ],
                ]);}

        $payload = $this->draftReservationService->releaseTokenReservations(
            (string) $data['reservation_token'],
            (int) auth()->id(),
            $token,
            $userId,
            'manual_release',
            null
        );

        return response()->json([
            'ok' => true,
            'data' => $payload,
        ]);
    }

    private function activeReservationQuantities(string $token, ?int $source = null): array
    {
        if ($token === '' || ! auth()->check()) {
            return [];
        }

        $this->draftReservationService->releaseExpiredDraftReservations($token, (int) auth()->id());

        return PreinvoiceDraftReservation::query()
            ->where('token', $token)
            ->where('source_warehouse_id',$source)
            ->where('user_id', auth()->id())
            ->whereNull('converted_at')
            ->whereNull('preinvoice_order_id')
            ->whereIn('reservation_scope', ['temporary_online', 'temporary_in_person'])
            ->whereNull('released_at')
            ->whereNull('release_reason')
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->pluck('quantity', 'variant_id')
            ->mapWithKeys(fn ($quantity, $variantId) => [(int) $variantId => (int) $quantity])
            ->all();
    }

    public function area()
    {
        return response()->json([
            'data' => [
                'provinces' => IranLocations::provinces(),
            ],
        ]);
    }

    public function provinces()
    {
        return response()->json(IranLocations::provinces());
    }

    public function cities(int $province)
    {
        abort_unless(IranLocations::provinceExists($province), 404);

        return response()->json(IranLocations::cities($province));
    }

    public function shippings()
    {
        $items = ShippingMethod::query()
            ->select(['id', 'name', 'price'])
            ->orderBy('name')
            ->get()
            ->map(fn ($item) => [
                'id' => (int) $item->id,
                'name' => $item->name,
                'price' => (int) $item->price,
            ])
            ->values();

        return response()->json([
            'data' => [
                'shippings' => [
                    'data' => $items,
                ],
            ],
        ]);
    }
}
