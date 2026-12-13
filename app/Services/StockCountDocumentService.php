<?php

namespace App\Services;

use App\Exceptions\StockCountFinalizeValidationException;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockCountDocument;
use App\Models\StockCountDocumentHistory;
use App\Models\StockCountDocumentItem;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Support\StockCountQuantityCalculator as Quantities;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockCountDocumentService
{
    public function __construct(
        private readonly ReservationQueryService $reservations,
        private readonly BundleComponentStocktakeService $bundleStocktake,
    )
    {
    }

    public function centralWarehouse(): Warehouse
    {
        return Warehouse::firstOrCreate(['type' => 'central', 'name' => 'انبار مرکزی'], ['is_active' => true]);
    }

    /** Recover a saved legacy batch as one draft; never recapture or apply stock. */
    public function consolidateLegacyDraftBatch(int $batchId, int $userId): StockCountDocument
    {
        return DB::transaction(function () use ($batchId, $userId) {
            $request = DB::table('stocktake_requests')->where('id', $batchId)->lockForUpdate()->first();
            abort_unless($request && $request->operation === 'drafts', 404);
            $ids = \App\Http\Controllers\StocktakeBatchArchiveController::documentIds((string) $request->response);
            abort_unless(count($ids) >= 2, 422, 'فهرست اسناد ذخیره‌شده معتبر نیست.');
            $existing = StockCountDocument::whereIn('id', $ids)->get();
            $targets = $existing->pluck('superseded_by_id')->unique();
            if ($existing->count() === count($ids) && $targets->count() === 1 && $targets->first()) {
                return StockCountDocument::findOrFail($targets->first());
            }
            $group = app(StocktakeLegacyArchiveService::class)->find($batchId);
            abort_unless($group && $group->status === 'draft', 409, 'وضعیت اسناد تغییر کرده است؛ آرشیو را تازه کنید.');
            // Match the category -> document lock order used by normal category saves.
            $categoryIds = Category::selfAndDescendantIds($group->category_id);
            Category::orderBy('id')->lockForUpdate()->get(['id']);
            $documents = StockCountDocument::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_if($documents->contains(fn ($d) => $d->status !== 'draft' || $d->superseded_by_id || $d->finalized_at), 409);
            foreach (StockCountDocument::where('type', 'category')->where('status', 'draft')
                ->whereNull('superseded_by_id')->lockForUpdate()->get() as $draft) {
                abort_if(array_intersect($categoryIds, Category::selfAndDescendantIds($draft->category_id)) !== [],
                    409, 'پیش‌نویس دسته‌ای هم‌پوشان وجود دارد؛ ادغام خودکار انجام نشد.');
            }
            $items = StockCountDocumentItem::whereIn('document_id', $ids)->orderBy('id')->lockForUpdate()->get();
            $counted = $items->whereNotNull('actual_quantity');
            abort_if($counted->isEmpty() || $counted->count() > 50000
                || $items->pluck('product_variant_id')->unique()->count() !== $items->count(), 422,
                'شمارش ذخیره‌شده خالی یا دارای تنوع تکراری است؛ هیچ تغییری انجام نشد.');
            Warehouse::whereKey($group->warehouse_id)->lockForUpdate()->firstOrFail();
            $document = StockCountDocument::create([
                'document_number' => $this->nextDocumentNumber(), 'type' => 'category',
                'warehouse_id' => $group->warehouse_id, 'category_id' => $group->category_id,
                'scope_name' => $group->scope_name, 'document_date' => $group->document_date,
                'status' => 'draft', 'description' => 'ادامه شمارش دسته‌ای ذخیره‌شده شماره '.$batchId,
                'created_by' => $group->created_by, 'updated_by' => $userId,
            ]);
            foreach ($counted->chunk(500) as $chunk) {
                $rows = $chunk->map(function ($item) use ($document) {
                    $row = $item->getAttributes();
                    unset($row['id']);
                    $row['document_id'] = $document->id;
                    return $row;
                })->all();
                StockCountDocumentItem::insert($rows);
            }
            $this->refreshSummary($document);
            StockCountDocument::whereIn('id', $ids)->update(['superseded_by_id' => $document->id]);
            $this->addHistory($document->id, 'consolidated', ['source_document_ids' => $ids],
                ['status' => 'draft', 'batch_id' => $batchId], 'یکپارچه‌سازی شمارش‌های ذخیره‌شده؛ بدون تغییر موجودی یا بازنشانی شمارش', $userId);
            return $document->fresh();
        }, 3);
    }

    public function activeReserved(ProductVariant $variant): int
    {
        return (int) ($this->reservations->quantitiesByVariant(
            productId: (int) $variant->product_id,
            variantIds: [(int) $variant->id],
        )->get((int) $variant->id, 0));
    }

    /** Bind a batch confirmation to the exact saved counts shown for review. */
    public function reviewToken(StockCountDocument $document): string
    {
        $rows = $document->items()->orderBy('product_variant_id')->get()->map(static fn ($item) => [
            (int) $item->product_variant_id,
            (int) $item->product_id,
            $item->actual_quantity === null ? null : (int) $item->actual_quantity,
            (int) $item->system_available_at_start,
            (int) $item->reserved_at_start,
            (int) $item->bundle_free_at_start,
            (int) $item->bundle_reserved_at_start,
            (int) $item->site_held_at_start,
            (int) $item->expected_physical_at_start,
            $item->warehouse_stock_updated_at_start?->toDateTimeString(),
            $item->stock_updated_at_start?->toDateTimeString(),
            $item->product_name_snapshot,
            $item->variant_name_snapshot,
            $item->sku_snapshot,
            $item->description,
        ])->all();
        return hash('sha256', json_encode([
            (int) $document->id,
            (string) ($document->type ?? 'product'),
            (int) ($document->product_id ?? 0),
            (int) ($document->category_id ?? 0),
            (string) ($document->scope_name ?? ''),
            $document->document_date?->format('Y-m-d'),
            $document->description,
            $rows,
        ], JSON_THROW_ON_ERROR));
    }

    public function createProductDraft(array $payload, int $userId): StockCountDocument
    {
        return app(InventoryCountFreezeService::class)->forStocktake(fn()=>DB::transaction(function () use ($payload, $userId) {
            app(InventoryCountFreezeService::class)->fence();
            $warehouse = $this->centralWarehouse();
            $product = Product::query()->findOrFail((int) $payload['product_id']);
            $this->assertCountableProduct($product);
            $this->validateCounts((int) $product->id, $payload);
            // Active site holds are captured in the protected site_held snapshot.
            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->first();
            if (! empty($payload['prevent_duplicate_draft']) && StockCountDocument::query()
                ->where('warehouse_id', $warehouse->id)->where('type', 'product')
                ->where('product_id', $product->id)->whereNull('superseded_by_id')->where('status', 'draft')
                ->lockForUpdate()->first(['id'])) {
                abort(409, 'برای این کالا پیش‌نویس باز وجود دارد. از آرشیو «ادامه شمارش» را بزنید.');
            }
            $document = StockCountDocument::create([
                'document_number' => $this->nextDocumentNumber(), 'type' => 'product', 'warehouse_id' => $warehouse->id,
                'product_id' => $product->id, 'document_date' => $payload['document_date'], 'status' => 'draft',
                'description' => $payload['description'] ?? null, 'created_by' => $userId, 'updated_by' => $userId,
            ]);
            $this->snapshotProductItems($document, $warehouse, $product, $payload);
            $this->refreshSummary($document);
            $this->addHistory($document->id, 'created', null, ['status' => 'draft', 'type' => 'product'], 'ایجاد پیش‌نویس انبارگردانی محصولی', $userId);
            return $document->fresh(['warehouse','product','items.variant']);
        }));
    }

    public function recountProductDraft(StockCountDocument $document, array $payload, int $userId): StockCountDocument
    {
        return app(InventoryCountFreezeService::class)->forStocktake(fn () => DB::transaction(function () use ($document, $payload, $userId) {
            app(InventoryCountFreezeService::class)->fence();
            $document = StockCountDocument::query()->lockForUpdate()->findOrFail($document->id);
            abort_unless($document->type === 'product' && $document->status === 'draft', 409, 'این سند دیگر پیش‌نویس قابل ویرایش نیست.');
            $this->assertNotSuperseded($document);
            abort_unless(! empty($payload['expected_review_token']), 422, 'ابتدا مقایسه شمارش را تأیید کنید.');
            $this->assertExpectedReview($document, $payload);

            $warehouse = $this->centralWarehouse();
            abort_unless((int) $document->warehouse_id === (int) $warehouse->id, 422, 'این پیش‌نویس متعلق به انبار مرکزی نیست.');
            $product = Product::query()->findOrFail($document->product_id);
            $this->assertCountableProduct($product);
            $this->validateCounts((int) $product->id, $payload);
            $quantities = array_filter($payload['actual_quantities'] ?? [], fn ($value) => $value !== null && $value !== '');
            if ($quantities === []) {
                throw ValidationException::withMessages(['actual_quantities' => 'برای جایگزینی، دست‌کم یک تعداد از شمارش فعلی وارد کنید.']);
            }

            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->first();
            $previous = [
                'document_date' => $document->document_date?->format('Y-m-d'),
                'actual_quantities' => $document->items()->whereNotNull('actual_quantity')->pluck('actual_quantity', 'product_variant_id')->all(),
            ];
            $document->items()->delete();
            $document->update(['document_date' => $payload['document_date'], 'updated_by' => $userId]);
            $this->snapshotProductItems($document, $warehouse, $product, $payload);
            $this->refreshSummary($document);
            $this->addHistory($document->id, 'updated', $previous, [
                'document_date' => $payload['document_date'],
                'actual_quantities' => $quantities,
            ], 'جایگزینی پیش‌نویس با شمارش جدید پس از تأیید مقایسه', $userId);

            return $document->fresh(['warehouse', 'product']);
        }));
    }

    private function snapshotProductItems(StockCountDocument $document, Warehouse $warehouse, Product $product, array $payload): void
    {
        $actuals = $payload['actual_quantities'] ?? [];
        $notes = $payload['notes'] ?? [];
        $rows = [];
        ProductVariant::query()->where('product_id', $product->id)->orderBy('id')->chunkById(500, function ($variants) use (&$rows, $document, $warehouse, $product, $actuals, $notes) {
            $ids = $variants->pluck('id')->all();
            $bundleQuantities = $this->bundleStocktake->quantitiesByComponent($ids);
            $stocks = WarehouseStock::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)
                ->whereIn('product_variant_id', $ids)->get()->keyBy('product_variant_id');
            $reservedByVariant = $this->reservations->quantitiesByVariant(productId: (int) $product->id, variantIds: $ids);
            foreach ($variants as $variant) {
                $stock = $stocks->get($variant->id) ?? $this->lockOrCreateStock((int) $warehouse->id, (int) $product->id, (int) $variant->id, false);
                $available = (int) $stock->quantity;
                $reserved = (int) $reservedByVariant->get($variant->id, 0);

                $actual = array_key_exists($variant->id, $actuals)
                          && $actuals[$variant->id] !== ''
                          && $actuals[$variant->id] !== null
                    ? (int) $actuals[$variant->id]
                    : null;

                $rows[] = $this->itemPayload(
                    $document,
                    $warehouse,
                    $product,
                    $variant,
                    $stock,
                    $available,
                    $reserved,
                    $actual,
                    $notes[$variant->id] ?? null,
                    $bundleQuantities[$variant->id]['free'] ?? 0,
                    $bundleQuantities[$variant->id]['reserved'] ?? 0,
                    $bundleQuantities[$variant->id]['site_held'] ?? 0
                );
            }
            if (count($rows) >= 500) { StockCountDocumentItem::insert($rows); $rows = []; }
        });
        if ($rows) StockCountDocumentItem::insert($rows);
    }

    public function updateProductDraft(StockCountDocument $document, array $payload, int $userId): StockCountDocument
    {
        if ($document->status !== 'draft') abort(422, 'فقط سند پیش‌نویس قابل ویرایش است.');
        return DB::transaction(function () use ($document, $payload, $userId) {
            $document = StockCountDocument::query()->lockForUpdate()->findOrFail($document->id);
            if ($document->status !== 'draft') abort(422, 'فقط سند پیش‌نویس قابل ویرایش است.');
            $this->assertNotSuperseded($document);
            $this->assertExpectedReview($document, $payload);
            $this->assertCountableProduct(Product::query()->findOrFail($document->product_id));
            $this->validateCounts((int) $document->product_id, $payload);
            $currentVariantIds = ProductVariant::query()->where('product_id', $document->product_id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
            $savedVariantIds = $document->items()->orderBy('product_variant_id')->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();
            if ($currentVariantIds !== $savedVariantIds) {
                throw ValidationException::withMessages(['actual_quantities' => 'تنوع‌های این محصول پس از ایجاد سند تغییر کرده‌اند؛ شمارش‌های قبلی حفظ شد. برای فهرست جدید سند تازه بسازید.']);
            }
            $actuals = $payload['actual_quantities'] ?? [];
            $notes = $payload['notes'] ?? [];
            $document->update(['document_date' => $payload['document_date'], 'description' => $payload['description'] ?? null, 'updated_by' => $userId]);
            $changedIds = array_unique(array_merge(array_keys($actuals), array_keys($notes)));
            foreach ($document->items()->whereIn('product_variant_id', $changedIds)->lockForUpdate()->get() as $item) {
                $vid = (int) $item->product_variant_id;
                // A paginated or filtered form must not erase quantities that
                // were saved previously but were not included in this request.
                $updates = [];
                if (array_key_exists($vid, $actuals)) {
                    $updates['actual_quantity'] = $actuals[$vid] === '' || $actuals[$vid] === null
                        ? null : (int) $actuals[$vid];
                }
                if (array_key_exists($vid, $notes)) $updates['description'] = $notes[$vid];
                if ($updates !== []) $item->update($updates);
            }
            $this->refreshSummary($document);
            $this->addHistory($document->id, 'updated', null, ['status' => 'draft'], 'ذخیره پیش‌نویس انبارگردانی محصولی', $userId);
            return $document->fresh(['warehouse','product','items.variant']);
        });
    }


    /**
     * Save one category-scoped document containing only variants with an
     * explicit count. A missing/blank input is never converted to zero.
     */
    public function saveCategoryDraft(array $payload, int $userId): StockCountDocument
    {
        return app(InventoryCountFreezeService::class)->forStocktake(fn () => DB::transaction(function () use ($payload, $userId) {
            app(InventoryCountFreezeService::class)->fence();

            $data = \Illuminate\Support\Facades\Validator::make($payload, [
                'category_id' => ['required', 'integer', 'min:1', 'exists:categories,id'],
                'document_id' => ['nullable', 'integer', 'min:1', 'exists:stock_count_documents,id'],
                'expected_review_token' => ['nullable', 'string', 'size:64'],
                'document_date' => ['nullable', 'date'],
                'actual_quantities' => ['nullable', 'array', 'max:50000'],
                'actual_quantities.*' => ['required', 'integer', 'min:0', 'max:2147483647'],
                'removed_variant_ids' => ['nullable', 'array', 'max:50000'],
                'removed_variant_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
                'notes' => ['nullable', 'array', 'max:50000'],
                'notes.*' => ['nullable', 'string', 'max:1000'],
            ])->validate();

            $categoryId = (int) $data['category_id'];
            $categoryTree = Category::query()->get(['id', 'parent_id'])->keyBy('id');
            $category = $categoryTree->get($categoryId);
            abort_unless($category, 404);
            $categoryIds = array_map('intval', Category::selfAndDescendantIds($categoryId));

            // Lock both the selected scope and its ancestors. A parent-scope
            // draft and a child-scope draft must not be created concurrently.
            $categoryLockIds = $categoryIds;
            $parentId = (int) ($category->parent_id ?? 0);
            $seenParents = [];
            while ($parentId > 0 && ! isset($seenParents[$parentId]) && $categoryTree->has($parentId)) {
                $seenParents[$parentId] = true;
                $categoryLockIds[] = $parentId;
                $parentId = (int) ($categoryTree->get($parentId)->parent_id ?? 0);
            }
            Category::query()->whereIn('id', array_values(array_unique($categoryLockIds)))
                ->orderBy('id')->lockForUpdate()->get();
            $category = Category::query()->findOrFail($categoryId);
            $actuals = $data['actual_quantities'] ?? [];
            $notes = $data['notes'] ?? [];
            $removedIds = array_map('intval', $data['removed_variant_ids'] ?? []);
            $actualIds = array_map('intval', array_keys($actuals));
            sort($removedIds, SORT_NUMERIC);
            sort($actualIds, SORT_NUMERIC);
            $noteIds = array_map('intval', array_keys($notes));

            foreach (array_merge(array_keys($actuals), array_keys($notes)) as $key) {
                if (! ctype_digit((string) $key) || (string) (int) $key !== (string) $key) {
                    throw ValidationException::withMessages([
                        'actual_quantities' => 'شناسهٔ تنوع شمارش‌شده معتبر نیست.',
                    ]);
                }
            }

            if (array_diff($noteIds, $actualIds) !== []) {
                throw ValidationException::withMessages([
                    'notes' => 'یادداشت فقط برای تنوعی ثبت می‌شود که شمارش صریح دارد.',
                ]);
            }

            if (array_intersect($actualIds, $removedIds) !== []) {
                throw ValidationException::withMessages([
                    'removed_variant_ids' => 'یک تنوع نمی‌تواند هم‌زمان شمارش‌شده و حذف‌شده باشد.',
                ]);
            }

            $document = null;
            $isNewDocument = true;
            $existingItems = collect();
            if (! empty($data['document_id'])) {
                $document = StockCountDocument::query()->lockForUpdate()->findOrFail((int) $data['document_id']);
                $isNewDocument = false;
                abort_unless($document->type === 'category' && (int) $document->category_id === $categoryId, 404);
                if ($document->status !== 'draft') {
                    abort(422, 'فقط پیش‌نویس دسته‌ای قابل ویرایش است.');
                }
                $this->assertNotSuperseded($document);
                if (empty($data['expected_review_token'])) {
                    abort(409, 'برای ویرایش پیش‌نویس، صفحه را تازه‌سازی کنید تا توکن بررسی دریافت شود.');
                }
                $this->assertExpectedReview($document, $data);
                $document->items()->whereNull('actual_quantity')->lockForUpdate()->delete();
                $existingItems = $document->items()->whereNotNull('actual_quantity')
                    ->lockForUpdate()->orderBy('product_variant_id')->get()->keyBy('product_variant_id');
                $existingIds = $existingItems->keys()->map(fn ($id) => (int) $id)->all();

                if (array_diff($removedIds, $existingIds) !== []) {
                    throw ValidationException::withMessages([
                        'removed_variant_ids' => 'تنوع حذف‌شده در این سند وجود ندارد؛ صفحه را تازه‌سازی کنید.',
                    ]);
                }

                $existingCountedIds = $existingItems->filter(fn ($item) => $item->actual_quantity !== null)
                    ->keys()->map(fn ($id) => (int) $id)->all();
                $remainingIds = array_values(array_unique(array_merge(
                    array_diff($existingCountedIds, $removedIds),
                    $actualIds,
                )));
                $remainingCount = count($remainingIds);
                if ($remainingCount < 1) {
                    throw ValidationException::withMessages([
                        'actual_quantities' => 'برای نگهداری پیش‌نویس، حداقل یک تنوع باید صریحاً شمارش شده باشد.',
                    ]);
                }
                if ($remainingCount > 50000) {
                    throw ValidationException::withMessages([
                        'actual_quantities' => 'هر سند حداکثر می‌تواند ۵۰ هزار تنوع شمارش‌شده داشته باشد.',
                    ]);
                }
            } else {
                if ($removedIds !== []) {
                    throw ValidationException::withMessages([
                        'removed_variant_ids' => 'در سند جدید، تنوعی برای حذف وجود ندارد.',
                    ]);
                }
                if ($actualIds === []) {
                    throw ValidationException::withMessages([
                        'actual_quantities' => 'حداقل یک تنوع را با عدد صریح شمارش کنید؛ خانهٔ خالی به معنی شمارش‌نشده است.',
                    ]);
                }
                $activeDrafts = StockCountDocument::query()
                    ->where('type', 'category')
                    ->where('status', 'draft')
                    ->whereNull('superseded_by_id')
                    ->whereIn('category_id', array_values(array_unique($categoryLockIds)))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id', 'category_id']);
                foreach ($activeDrafts as $activeDraft) {
                    $activeScope = array_map('intval', Category::selfAndDescendantIds((int) $activeDraft->category_id));
                    if (array_intersect($categoryIds, $activeScope) !== []) {
                        abort(409, 'برای این دسته یا یکی از محدوده‌های هم‌پوشان پیش‌نویس وجود دارد؛ همان سند را ادامه دهید.');
                    }
                }
            }

            $existingIds = $existingItems->keys()->map(fn ($id) => (int) $id)->all();
            // Unchanged saved rows are not revalidated against today's category
            // tree. Only new or changed counts need a current scope check; this
            // lets a user remove a stale row without refreshing its snapshot.
            $idsToValidate = array_values(array_filter($actualIds, function (int $id) use ($actuals, $existingItems) {
                $existing = $existingItems->get($id);
                return ! $existing || $existing->actual_quantity === null
                    || (int) $existing->actual_quantity !== (int) $actuals[$id];
            }));
            if ($idsToValidate === [] && ! $document && $actualIds === []) {
                throw ValidationException::withMessages([
                    'actual_quantities' => 'هیچ تنوعی برای ذخیرهٔ شمارش وجود ندارد.',
                ]);
            }

            $newIds = array_values(array_diff($actualIds, $existingIds));
            $warehouse = $this->centralWarehouse();
            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->first();
            if ($document && (int) $document->warehouse_id !== (int) $warehouse->id) {
                abort(422, 'انبار سند با انبار مرکزی پروژه همخوان نیست.');
            }

            // Lock automatic bundle products before target products, variants,
            // and central warehouse stock rows.
            $bundleQuantities = $newIds === []
                ? []
                : $this->bundleStocktake->quantitiesByComponent($newIds, true);

            $products = collect();
            $variants = collect();
            if ($idsToValidate !== []) {
                $productIdsByVariant = ProductVariant::query()->whereIn('id', $idsToValidate)->pluck('product_id', 'id');
                if ($productIdsByVariant->count() !== count($idsToValidate)) {
                    throw ValidationException::withMessages([
                        'actual_quantities' => 'یکی از تنوع‌های انتخاب‌شده دیگر وجود ندارد؛ شمارش را تازه‌سازی کنید.',
                    ]);
                }
                $productIds = $productIdsByVariant->values()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
                $products = Product::query()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $variants = ProductVariant::query()->whereIn('id', $idsToValidate)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                foreach ($variants as $variant) {
                    $product = $products->get((int) $variant->product_id);
                    if (! $product || ! in_array((int) $product->category_id, $categoryIds, true)) {
                        throw ValidationException::withMessages([
                            'actual_quantities' => 'یکی از تنوع‌ها خارج از دسته یا زیردستهٔ انتخاب‌شده است؛ هیچ تغییری ذخیره نشد.',
                        ]);
                    }
                    $this->assertCountableProduct($product);
                }
            }

            if (! $document) {
                $documentDate = $data['document_date'] ?? now('Asia/Tehran')->toDateString();
                $document = StockCountDocument::create([
                    'document_number' => $this->nextDocumentNumber(),
                    'type' => 'category',
                    'warehouse_id' => $warehouse->id,
                    'product_id' => null,
                    'category_id' => $categoryId,
                    'scope_name' => $category->name,
                    'document_date' => $documentDate,
                    'status' => 'draft',
                    'description' => 'انبارگردانی دسته‌ای «'.$category->name.'»',
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
            } else {
                $documentDate = $data['document_date'] ?? $document->document_date?->format('Y-m-d') ?? now('Asia/Tehran')->toDateString();
                $document->update([
                    'document_date' => $documentDate,
                    'updated_by' => $userId,
                ]);
            }

            foreach ($removedIds as $variantId) {
                $existingItems->get($variantId)?->delete();
            }

            foreach ($actualIds as $variantId) {
                $actual = (int) $actuals[$variantId];
                $item = $existingItems->get($variantId);

                if ($item) {
                    $updates = [
                        'actual_quantity' => $actual,
                        'difference_quantity' => $actual - (int) $item->expected_physical_at_start,
                    ];
                    if (array_key_exists($variantId, $notes)) {
                        $updates['description'] = $notes[$variantId];
                    }
                    $item->update($updates);
                    continue;
                }

                $variant = $variants->get($variantId);
                $product = $products->get((int) $variant->product_id);
                $stock = $this->lockOrCreateStock((int) $warehouse->id, (int) $product->id, (int) $variant->id, true);
                $available = (int) $stock->quantity;
                $reserved = $this->activeReserved($variant);
                $bundle = $bundleQuantities[$variantId] ?? [];
                StockCountDocumentItem::create($this->itemPayload(
                    $document,
                    $warehouse,
                    $product,
                    $variant,
                    $stock,
                    $available,
                    $reserved,
                    $actual,
                    $notes[$variantId] ?? null,
                    (int) ($bundle['free'] ?? 0),
                    (int) ($bundle['reserved'] ?? 0),
                    (int) ($bundle['site_held'] ?? 0),
                ));
            }

            $this->refreshSummary($document);
            $this->addHistory(
                (int) $document->id,
                $isNewDocument ? 'created' : 'updated',
                null,
                ['status' => 'draft', 'type' => 'category', 'counted_variants' => (int) $document->counted_count],
                $isNewDocument ? 'ایجاد پیش‌نویس انبارگردانی دسته‌ای' : 'به‌روزرسانی پیش‌نویس انبارگردانی دسته‌ای',
                $userId,
            );

            return $document->fresh(['warehouse', 'category', 'items.variant', 'creator']);
        }, 3));
    }

    private function finalizeCategory(StockCountDocument $document, int $userId, array $payload): StockCountDocument
    {
        return app(InventoryCountFreezeService::class)->forStocktake(fn () => DB::transaction(function () use ($document, $userId, $payload) {
            app(InventoryCountFreezeService::class)->fence();

            // Use the same category-scope -> document lock order as draft saves.
            $preflight = StockCountDocument::query()->findOrFail($document->id);
            abort_unless($preflight->type === 'category' && $preflight->category_id, 404);
            $categoryId = (int) $preflight->category_id;
            $categoryTree = Category::query()->get(['id', 'parent_id'])->keyBy('id');
            $category = $categoryTree->get($categoryId);
            abort_unless($category, 404);
            $categoryIds = array_map('intval', Category::selfAndDescendantIds($categoryId));
            $categoryLockIds = $categoryIds;
            $parentId = (int) ($category->parent_id ?? 0);
            $seenParents = [];
            while ($parentId > 0 && ! isset($seenParents[$parentId]) && $categoryTree->has($parentId)) {
                $seenParents[$parentId] = true;
                $categoryLockIds[] = $parentId;
                $parentId = (int) ($categoryTree->get($parentId)->parent_id ?? 0);
            }
            Category::query()->whereIn('id', array_values(array_unique($categoryLockIds)))
                ->orderBy('id')->lockForUpdate()->get();

            $document = StockCountDocument::query()->lockForUpdate()->findOrFail($preflight->id);
            if ($document->type !== 'category' || (int) $document->category_id !== $categoryId) {
                abort(409, 'محدودهٔ سند هنگام ثبت نهایی تغییر کرده است؛ صفحه را تازه‌سازی کنید.');
            }
            if ($document->status !== 'draft') {
                abort(422, 'فقط پیش‌نویس دسته‌ای قابل نهایی‌سازی است.');
            }
            $this->assertNotSuperseded($document);
            if (empty($payload['expected_review_token'])) {
                abort(409, 'برای ثبت نهایی، صفحه بررسی را تازه‌سازی کنید تا توکن تأیید دریافت شود.');
            }
            $this->assertExpectedReview($document, $payload);

            $category = Category::query()->findOrFail($categoryId);
            $categoryIds = array_map('intval', Category::selfAndDescendantIds($categoryId));
            $warehouse = $this->centralWarehouse();
            if ((int) $document->warehouse_id !== (int) $warehouse->id) {
                abort(422, 'انبار سند با انبار مرکزی پروژه همخوان نیست.');
            }

            // Uncounted rows are never part of the operation, even if a legacy
            // draft happens to contain a null actual_quantity item.
            $items = $document->items()->whereNotNull('actual_quantity')
                ->orderBy('product_variant_id')->lockForUpdate()->get();
            if ($items->isEmpty()) {
                throw new StockCountFinalizeValidationException(
                    'هیچ تنوعی با شمارش صریح در این سند وجود ندارد؛ موجودی تغییر نکرد.',
                    [[
                        'variant_id' => null,
                        'variant_name' => $document->scope_name ?: 'دسته',
                        'reason_code' => 'no_counted_variants',
                        'reason' => 'برای ثبت نهایی، حداقل یک تنوع باید با عدد صریح شمارش شده باشد.',
                    ]],
                );
            }

            $variantIds = $items->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();
            if (count($variantIds) !== count(array_unique($variantIds))) {
                abort(409, 'یک تنوع بیش از یک‌بار در سند ثبت شده است؛ ثبت نهایی متوقف شد.');
            }

            $productIdsByVariant = ProductVariant::query()->whereIn('id', $variantIds)->pluck('product_id', 'id');
            $productIds = $items->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

            // Match the bundle checkout lock order: bundle products first,
            // then counted products, variants, and central warehouse stocks.
            $bundleQuantities = $this->bundleStocktake->quantitiesByComponent($variantIds, true);
            $products = Product::query()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $variants = ProductVariant::query()->whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $conflicts = [];
            foreach ($items as $item) {
                $variantId = (int) $item->product_variant_id;
                $variant = $variants->get($variantId);
                $product = $products->get((int) $item->product_id);

                if (! $variant || ! $product || (int) $variant->product_id !== (int) $item->product_id
                    || ! in_array((int) $product->category_id, $categoryIds, true)
                    || (int) ($productIdsByVariant->get($variantId) ?? 0) !== (int) $item->product_id) {
                    $conflicts[] = $this->finalizeConflict(
                        $item,
                        'variant_scope_changed',
                        'کالا یا تنوع این ردیف پس از شروع شمارش از محدودهٔ دسته خارج شده یا تغییر کرده است.',
                        (int) $item->actual_quantity,
                        null,
                        null,
                    );
                    continue;
                }

                try {
                    $this->assertCountableProduct($product);
                } catch (ValidationException $exception) {
                    $conflicts[] = $this->finalizeConflict(
                        $item,
                        'uncountable_product',
                        'این کالا اکنون از نوع بستهٔ خودکار است و نباید جداگانه انبارگردانی شود.',
                        (int) $item->actual_quantity,
                        null,
                        null,
                    );
                }
            }

            if ($conflicts !== []) {
                throw new StockCountFinalizeValidationException(
                    'محدودهٔ کالاهای سند تغییر کرده است؛ هیچ موجودی اعمال نشد.',
                    $conflicts,
                );
            }

            $stocks = WarehouseStock::query()
                ->where('warehouse_id', $warehouse->id)
                ->whereIn('product_variant_id', $variantIds)
                ->orderBy('product_variant_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('product_variant_id');

            foreach ($items as $item) {
                $variantId = (int) $item->product_variant_id;
                if (! $stocks->has($variantId)) {
                    $stocks[$variantId] = $this->lockOrCreateStock(
                        (int) $warehouse->id,
                        (int) $item->product_id,
                        $variantId,
                        true,
                    );
                }
            }

            foreach ($items as $item) {
                $variantId = (int) $item->product_variant_id;
                $variant = $variants->get($variantId);
                $stock = $stocks->get($variantId);
                $reserved = $this->activeReserved($variant);
                $available = (int) $stock->quantity;
                $actual = (int) $item->actual_quantity;
                $bundle = $bundleQuantities[$variantId] ?? [];
                $bundleFree = (int) ($bundle['free'] ?? 0);
                $bundleReserved = (int) ($bundle['reserved'] ?? 0);
                $siteHeld = (int) ($bundle['site_held'] ?? 0);

                if ($available !== (int) $item->system_available_at_start) {
                    $conflicts[] = $this->finalizeConflict($item, 'stock_changed', 'موجودی این تنوع پس از شروع شمارش تغییر کرده است. اطلاعات را تازه‌سازی کنید.', $actual, $reserved, $available);
                }
                if ($item->warehouse_stock_updated_at_start && $stock->updated_at
                    && ! $item->warehouse_stock_updated_at_start->equalTo($stock->updated_at)) {
                    $conflicts[] = $this->finalizeConflict($item, 'stock_changed_since_snapshot', 'موجودی این تنوع پس از شروع شمارش جابه‌جا شده است؛ شمارش باید بازبینی شود.', $actual, $reserved, $available);
                }
                if ($reserved !== (int) $item->reserved_at_start) {
                    $conflicts[] = $this->finalizeConflict($item, 'reservation_changed', 'رزرو فعال این تنوع پس از شروع شمارش تغییر کرده است. اطلاعات را تازه‌سازی کنید.', $actual, $reserved, $available);
                }
                if ($bundleFree !== (int) $item->bundle_free_at_start
                    || $bundleReserved !== (int) $item->bundle_reserved_at_start
                    || $siteHeld !== (int) $item->site_held_at_start) {
                    $conflicts[] = $this->finalizeConflict($item, 'protected_stock_changed', 'سهم سبد یا رزرو فیزیکی سایت پس از شروع شمارش تغییر کرده است. سند جدید تهیه کنید.', $actual, $reserved, $available);
                }
                if (Quantities::availableAfterCount($actual, $reserved, $bundleFree, $bundleReserved, $siteHeld) < 0) {
                    $conflicts[] = $this->finalizeConflict($item, 'actual_below_protected', 'موجودی واقعی کمتر از مجموع رزرو عادی، سهم سبد و رزرو سایت است.', $actual, $reserved, $available);
                }
            }

            if ($conflicts !== []) {
                throw new StockCountFinalizeValidationException(
                    'امکان ثبت نهایی سند دسته‌ای وجود ندارد؛ هیچ‌کدام از ردیف‌ها تغییر نکردند.',
                    $conflicts,
                );
            }

            $affectedProducts = [];
            foreach ($items as $item) {
                $variantId = (int) $item->product_variant_id;
                $stock = $stocks->get($variantId);
                $reserved = (int) $item->reserved_at_start;
                $actual = (int) $item->actual_quantity;
                $newAvailable = Quantities::availableAfterCount(
                    $actual,
                    $reserved,
                    (int) $item->bundle_free_at_start,
                    (int) $item->bundle_reserved_at_start,
                    (int) $item->site_held_at_start,
                );
                $difference = $actual - (int) $item->expected_physical_at_start;
                $before = (int) $stock->quantity;

                $stock->update(['quantity' => $newAvailable]);
                WarehouseStockService::syncVariantStockFromCentral($variantId);
                $item->update([
                    'actual_quantity' => $actual,
                    'new_available' => $newAvailable,
                    'difference_quantity' => $difference,
                    'system_quantity' => (int) $item->system_available_at_start,
                ]);

                if ($difference !== 0) {
                    StockMovement::create([
                        'product_id' => (int) $item->product_id,
                        'product_variant_id' => $variantId,
                        'warehouse_id' => (int) $warehouse->id,
                        'user_id' => $userId,
                        'type' => $difference > 0 ? 'in' : 'out',
                        'reason' => 'adjustment',
                        'transaction_type' => 'stocktake_adjustment',
                        'quantity' => abs($newAvailable - $before),
                        'stock_before' => $before,
                        'stock_after' => $newAvailable,
                        'note' => 'تعدیل ناشی از انبارگردانی سند '.$document->document_number,
                        'reference' => $document->document_number,
                        'reference_type' => 'stock_count_document',
                        'reference_id' => $document->id,
                    ]);
                }

                $affectedProducts[(int) $item->product_id] = true;
            }

            foreach (array_keys($affectedProducts) as $productId) {
                WarehouseStockService::syncProductStockFromCentral((int) $productId);
            }

            $this->refreshSummary($document);
            $document->update([
                'status' => 'finalized',
                'finalized_by' => $userId,
                'finalized_at' => now(),
                'updated_by' => $userId,
            ]);
            $this->addHistory(
                (int) $document->id,
                'finalized',
                null,
                ['status' => 'finalized', 'type' => 'category', 'counted_variants' => $items->count()],
                'اعمال انبارگردانی دسته‌ای در انبار مرکزی',
                $userId,
            );

            DB::afterCommit(fn () => logger()->info('سند انبارگردانی دسته‌ای اعمال شد', [
                'document_id' => $document->id,
                'document_number' => $document->document_number,
                'counted_variants' => $items->count(),
            ]));

            return $document->fresh(['warehouse', 'category', 'items.variant', 'creator', 'finalizer']);
        }, 3));
    }

    public function finalize(StockCountDocument $document, int $userId, bool $confirmEmptyAsZero = false, array $payload = []): StockCountDocument
    {
        if (($document->type ?? 'product') === 'category') {
            return $this->finalizeCategory($document, $userId, $payload);
        }

        // Explicit zero is a valid count; an empty value is always unresolved.
        // The legacy confirmation flag is intentionally ignored for safety.
        return app(InventoryCountFreezeService::class)->forStocktake(fn()=>DB::transaction(function () use ($document, $userId, $payload) {
            app(InventoryCountFreezeService::class)->fence();
            $document = StockCountDocument::query()->lockForUpdate()->findOrFail($document->id);
            if ($document->status !== 'draft') abort(422, 'فقط سند پیش‌نویس قابل نهایی‌سازی است.');
            $this->assertNotSuperseded($document);
            if (($document->type ?? 'product') !== 'product') abort(422, 'در این نسخه فقط انبارگردانی محصولی قابل اعمال است.');
            $this->assertExpectedReview($document, $payload);
            $this->assertCountableProduct(Product::query()->findOrFail($document->product_id));
            $this->validateCounts((int) $document->product_id, $payload);
            // Site-held quantities are checked against the saved protected snapshot below.
            $warehouse = $this->centralWarehouse();
            if ((int) $document->warehouse_id !== (int) $warehouse->id) abort(422, 'انبار سند با انبار مرکزی پروژه همخوان نیست.');
            $items = $document->items()->lockForUpdate()->orderBy('product_variant_id')->get();
            $actuals = $payload['actual_quantities'] ?? [];
            $notes = $payload['notes'] ?? [];
            foreach ($items as $item) {
                $vid = (int) $item->product_variant_id;
                if (array_key_exists($vid, $actuals) || array_key_exists((string) $vid, $actuals)) {
                    $rawActual = $actuals[$vid] ?? $actuals[(string) $vid];
                    $item->actual_quantity = $rawActual === '' || $rawActual === null ? null : (int) $rawActual;
                }
                if (array_key_exists($vid, $notes) || array_key_exists((string) $vid, $notes)) {
                    $item->description = $notes[$vid] ?? $notes[(string) $vid];
                }
            }
            $unresolved = $items->filter(static fn ($item) => $item->actual_quantity === null);
            if ($items->isEmpty() || $unresolved->isNotEmpty()) {
                $conflicts = $unresolved->take(30)->map(
                    fn ($item) => $this->finalizeConflict(
                        $item, 'uncounted_variant',
                        'این تنوع هنوز شمارش یا تعیین تکلیف نشده است؛ برای موجودی صفر، عدد ۰ را صریحاً وارد کنید.',
                        null, (int)$item->reserved_at_start, (int)$item->system_available_at_start
                    )
                )->values()->all();
                if ($items->isEmpty()) {
                    $conflicts[] = [
                        'variant_id'=>null,'variant_name'=>$document->product?->name ?: 'محصول سند',
                        'reason_code'=>'no_variants','reason'=>'سند هیچ تنوعی برای شمارش ندارد.',
                    ];
                }
                throw new StockCountFinalizeValidationException(
                    'ثبت نهایی تا تعیین تکلیف همه تنوع‌ها ممنوع است. '. $unresolved->count() .' تنوع بدون شمارش مانده است.',
                    $conflicts
                );
            }
            $variantIds = $items->pluck('product_variant_id')->map(fn($v)=>(int)$v)->all();
            $currentIds = ProductVariant::query()->where('product_id', (int) $document->product_id)->orderBy('id')->pluck('id')->map(fn($v)=>(int)$v)->all();
            $conflicts = [];
            if ($currentIds !== $variantIds) {
                $conflicts[] = [
                    'variant_id' => null,
                    'variant_name' => $document->product?->name ?: 'محصول سند',
                    'sku' => null,
                    'reason_code' => 'variant_set_changed',
                    'reason' => 'مجموعه تنوع‌های محصول پس از شروع انبارگردانی تغییر کرده است. سند را به‌روزرسانی کنید.',
                    'actual_quantity' => null,
                    'reserved_quantity' => null,
                    'current_quantity' => null,
                ];
            }
            // Lock bundle product rows BEFORE central stock rows, matching the
            // order used by allocation changes and bundle checkout.
            $bundleQuantities = $this->bundleStocktake->quantitiesByComponent($variantIds, true);
            $variants = ProductVariant::query()->whereIn('id', $variantIds)->lockForUpdate()->get()->keyBy('id');
            $stocks = WarehouseStock::query()->where('warehouse_id', $warehouse->id)->whereIn('product_variant_id', $variantIds)->lockForUpdate()->get()->keyBy('product_variant_id');
            foreach ($items as $item) if (! $stocks->has((int)$item->product_variant_id)) $stocks[(int)$item->product_variant_id] = $this->lockOrCreateStock($warehouse->id, (int)$document->product_id, (int)$item->product_variant_id, true);
            foreach ($items as $item) {
                $variant = $variants[(int)$item->product_variant_id] ?? null; $stock = $stocks[(int)$item->product_variant_id];
                $reserved = $variant ? $this->activeReserved($variant) : 0; $available = (int)$stock->quantity; $actual = $item->actual_quantity === null ? 0 : (int)$item->actual_quantity;
                if ($available !== (int)$item->system_available_at_start) $conflicts[] = $this->finalizeConflict($item, 'stock_changed', 'موجودی این تنوع پس از شروع شمارش تغییر کرده است. اطلاعات را تازه‌سازی کنید.', $actual, $reserved, $available);
                if ($item->warehouse_stock_updated_at_start && $stock->updated_at && ! $item->warehouse_stock_updated_at_start->equalTo($stock->updated_at)) {
                    $conflicts[] = $this->finalizeConflict($item, 'stock_changed_since_snapshot', 'موجودی این تنوع پس از شروع شمارش جابه‌جا شده است؛ حتی اگر دوباره به همان عدد برگشته باشد، شمارش باید بازبینی شود.', $actual, $reserved, $available);
                }
                if ($reserved !== (int)$item->reserved_at_start) $conflicts[] = $this->finalizeConflict($item, 'reservation_changed', 'رزرو فعال این تنوع پس از شروع شمارش تغییر کرده است. اطلاعات را تازه‌سازی کنید.', $actual, $reserved, $available);
                $bundleFree = (int) ($bundleQuantities[(int)$item->product_variant_id]['free'] ?? 0);
                $bundleReserved = (int) ($bundleQuantities[(int)$item->product_variant_id]['reserved'] ?? 0);
                $siteHeld = (int) ($bundleQuantities[(int)$item->product_variant_id]['site_held'] ?? 0);
                if ($siteHeld !== (int)$item->site_held_at_start) {
                    $conflicts[] = $this->finalizeConflict($item, 'site_hold_changed', 'رزرو فیزیکی سایت پس از شروع شمارش تغییر کرده است. سند جدید تهیه کنید.', $actual, $reserved, $available);
                }
                if ($bundleFree !== (int)$item->bundle_free_at_start || $bundleReserved !== (int)$item->bundle_reserved_at_start) {
                    $conflicts[] = $this->finalizeConflict($item, 'bundle_allocation_changed', 'سهم آزاد یا رزروشده سبد پس از شروع شمارش تغییر کرده است. سند جدید تهیه کنید.', $actual, $reserved, $available);
                }
                if (Quantities::availableAfterCount($actual, $reserved, $bundleFree, $bundleReserved, $siteHeld) < 0) {
                    $conflicts[] = $this->finalizeConflict($item, 'actual_below_protected', 'موجودی واقعی کمتر از مجموع رزرو عادی، سهم سبد و رزرو سایت است.', $actual, $reserved, $available);
                }
            }
            if ($conflicts) throw new StockCountFinalizeValidationException('امکان ثبت نهایی سند وجود ندارد. موارد مشخص‌شده را اصلاح کنید.', $conflicts);
            foreach ($items as $item) {
                $stock = $stocks[(int)$item->product_variant_id]; $reserved = (int)$item->reserved_at_start; $actual = $item->actual_quantity === null ? 0 : (int)$item->actual_quantity;
                $newAvailable = Quantities::availableAfterCount($actual, $reserved,
                    (int)$item->bundle_free_at_start, (int)$item->bundle_reserved_at_start, (int)$item->site_held_at_start);
                $diff = $actual - (int)$item->expected_physical_at_start; $before = (int)$stock->quantity;
                $stock->update(['quantity' => $newAvailable]);
                WarehouseStockService::syncVariantStockFromCentral((int)$item->product_variant_id);
                $item->update(['actual_quantity'=>$actual, 'new_available'=>$newAvailable, 'difference_quantity'=>$diff, 'system_quantity'=>(int)$item->system_available_at_start]);
                if ($diff !== 0) StockMovement::create(['product_id'=>(int)$item->product_id,'product_variant_id'=>(int)$item->product_variant_id,'warehouse_id'=>(int)$warehouse->id,'user_id'=>$userId,'type'=>$diff>0?'in':'out','reason'=>'adjustment','transaction_type'=>'stocktake_adjustment','quantity'=>abs($newAvailable-$before),'stock_before'=>$before,'stock_after'=>$newAvailable,'note'=>'تعدیل ناشی از انبارگردانی سند '.$document->document_number,'reference'=>$document->document_number,'reference_type'=>'stock_count_document','reference_id'=>$document->id]);
            }
            WarehouseStockService::syncProductStockFromCentral((int)$document->product_id);
            $this->refreshSummary($document);
            $document->update(['status'=>'finalized','finalized_by'=>$userId,'finalized_at'=>now(),'updated_by'=>$userId]);
            $this->addHistory($document->id, 'finalized', null, ['status'=>'finalized'], 'اعمال انبارگردانی محصولی در انبار مرکزی', $userId);
            DB::afterCommit(fn() => logger()->info('سند انبارگردانی اعمال شد', ['document_id'=>$document->id,'document_number'=>$document->document_number]));
            return $document->fresh(['warehouse','product','items.variant','creator','finalizer']);
        }));
    }

    public function cancel(StockCountDocument $document, int $userId, ?string $reason = null): StockCountDocument
    {
        return DB::transaction(function () use ($document, $userId, $reason) {
            $document = StockCountDocument::query()->lockForUpdate()->findOrFail($document->id);
            $this->assertNotSuperseded($document);
            if ($document->status === 'cancelled') return $document;
            if ($document->status !== 'draft') abort(422, 'لغو سند اعمال‌شده مجاز نیست.');
            $document->update(['status'=>'cancelled','cancelled_by'=>$userId,'cancelled_at'=>now(),'cancel_reason'=>$reason,'updated_by'=>$userId]);
            $this->addHistory($document->id, 'cancelled', null, ['status'=>'cancelled'], 'لغو پیش‌نویس انبارگردانی', $userId);
            return $document->fresh(['warehouse','product','items.variant']);
        });
    }

    public function variantsPage(int $productId, ?StockCountDocument $document = null, int $page = 1, int $limit = 100, ?string $q = null): array
    {
        $query = $document ? $document->items()->with('variant')->orderBy('product_variant_id') : ProductVariant::query()->where('product_id',$productId)->orderBy('id');
        if ($q) $query->where(function($x) use($q,$document){ $cols=$document?['variant_name_snapshot','sku_snapshot']:['variant_name','variant_code','variety_name','variety_code']; foreach($cols as $c) $x->orWhere($c,'like','%'.$q.'%'); });
        $p = $query->paginate($limit, ['*'], 'page', $page);
        $warehouse = $this->centralWarehouse();
        $ids = $document ? [] : $p->getCollection()->pluck('id')->all();
        $bundleQuantities = $ids === [] ? [] : $this->bundleStocktake->quantitiesByComponent($ids);
        $stocks = $ids === [] ? collect() : WarehouseStock::query()->where('warehouse_id', $warehouse->id)
            ->whereIn('product_variant_id', $ids)->get()->keyBy('product_variant_id');
        $reservedByVariant = $ids === [] ? collect() : $this->reservations->quantitiesByVariant(productId: $productId, variantIds: $ids);
        $rows = $p->getCollection()->map(function($row) use($document,$stocks,$reservedByVariant,$bundleQuantities){
            if ($document) return $this->itemResource($row);
            $stock = $stocks->get($row->id);
            $reserved = (int) $reservedByVariant->get($row->id, 0);
            $available = (int) ($stock?->quantity ?? 0);
            $bundleFree = $bundleQuantities[$row->id]['free'] ?? 0;
            $bundleReserved = $bundleQuantities[$row->id]['reserved'] ?? 0;
            $siteHeld = $bundleQuantities[$row->id]['site_held'] ?? 0;
            return ['variant_id'=>(int)$row->id,'name'=>$row->variant_name ?: $row->variety_name ?: ('#'.$row->id),'sku'=>$row->variant_code ?: $row->variety_code,'barcode'=>$row->variant_code,'sales_enabled'=>(bool)$row->sales_enabled && (bool)$row->is_active,'system_available'=>$available,'active_reserved'=>$reserved,'bundle_free'=>$bundleFree,'bundle_reserved'=>$bundleReserved,'site_held'=>$siteHeld,'expected_physical'=>Quantities::expectedPhysical($available, $reserved, $bundleFree, $bundleReserved, $siteHeld),'stock_updated_at'=>$stock?->updated_at?->toDateTimeString(),'actual_physical'=>null,'new_available'=>null,'difference'=>null,'note'=>null];
        })->values();
        return ['data'=>$rows,'meta'=>['current_page'=>$p->currentPage(),'last_page'=>$p->lastPage(),'has_more'=>$p->hasMorePages(),'total'=>$p->total()]];
    }

    private function finalizeConflict($item, string $reasonCode, string $reason, ?int $actual, ?int $reserved, ?int $current): array
    {
        return [
            'variant_id' => (int) $item->product_variant_id,
            'variant_name' => $item->variant_name_snapshot ?: ('#'.$item->product_variant_id),
            'sku' => $item->sku_snapshot,
            'reason_code' => $reasonCode,
            'reason' => $reason,
            'actual_quantity' => $actual,
            'reserved_quantity' => $reserved,
            'current_quantity' => $current,
            'expected_quantity' => (int) $item->expected_physical_at_start,
            'start_reserved_quantity' => (int) $item->reserved_at_start,
            'start_quantity' => (int) $item->system_available_at_start,
        ];
    }


    private function itemPayload(
        $document,
        $warehouse,
        $product,
        $variant,
        $stock,
        int $available,
        int $reserved,
        ?int $actual,
        ?string $note,
        int $bundleFree,
        int $bundleReserved,
        int $siteHeld
    ): array {
        $expected = Quantities::expectedPhysical(
            $available,
            $reserved,
            $bundleFree,
            $bundleReserved,
            $siteHeld
        );

        return [
            'document_id' => $document->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'warehouse_stock_id' => $stock->id,
            'product_name_snapshot' => $product->name,
            'variant_name_snapshot' => $variant->variant_name
                ?: $variant->variety_name
                    ?: ('#' . $variant->id),
            'sku_snapshot' => $variant->variant_code
                ?: $variant->variety_code,
            'system_quantity' => $available,
            'system_available_at_start' => $available,
            'reserved_at_start' => $reserved,
            'bundle_free_at_start' => $bundleFree,
            'bundle_reserved_at_start' => $bundleReserved,
            'site_held_at_start' => $siteHeld,
            'expected_physical_at_start' => $expected,
            'actual_quantity' => $actual,
            'new_available' => null,
            'difference_quantity' => $actual === null
                ? 0
                : $actual - $expected,
            'warehouse_stock_updated_at_start' => $stock->updated_at,
            'stock_updated_at_start' => $variant->updated_at,
            'description' => $note,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function itemResource($item): array
    {
        $actual = $item->actual_quantity;
        $reserved = (int) $item->reserved_at_start;
        $bundleFree = (int) $item->bundle_free_at_start;
        $bundleReserved = (int) $item->bundle_reserved_at_start;
        $siteHeld = (int) $item->site_held_at_start;

        return [
            'variant_id' => (int) $item->product_variant_id,
            'name' => $item->variant_name_snapshot,
            'sku' => $item->sku_snapshot,
            'barcode' => $item->sku_snapshot,
            'sales_enabled' => (bool) (
                $item->variant?->sales_enabled
                && $item->variant?->is_active
            ),
            'system_available' => (int) $item->system_available_at_start,
            'active_reserved' => $reserved,
            'bundle_free' => $bundleFree,
            'bundle_reserved' => $bundleReserved,
            'site_held' => $siteHeld,
            'expected_physical' => (int) $item->expected_physical_at_start,
            'stock_updated_at' =>
                $item->warehouse_stock_updated_at_start?->toDateTimeString(),
            'actual_physical' => $actual,
            'new_available' => $actual === null
                ? null
                : Quantities::availableAfterCount(
                    (int) $actual,
                    $reserved,
                    $bundleFree,
                    $bundleReserved,
                    $siteHeld
                ),
            'difference' => $actual === null
                ? null
                : $actual - (int) $item->expected_physical_at_start,
            'note' => $item->description,
        ];
    }

    private function validateCounts(int $productId, array $payload): void
    {
        \Illuminate\Support\Facades\Validator::make($payload, [
            'actual_quantities' => ['nullable', 'array'],
            'actual_quantities.*' => [
                'nullable', 'integer', 'min:0', 'max:2147483647'
            ],
            'notes' => ['nullable', 'array'],
            'notes.*' => ['nullable', 'string', 'max:1000'],
        ])->validate();

        $keys = array_unique(array_merge(
            array_keys($payload['actual_quantities'] ?? []),
            array_keys($payload['notes'] ?? [])
        ));

        if ($keys === []) {
            return;
        }

        $allowed = ProductVariant::query()
            ->where('product_id', $productId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($keys as $key) {
            if (
                ! ctype_digit((string) $key)
                || (string) (int) $key !== (string) $key
                || ! in_array((int) $key, $allowed, true)
            ) {
                throw ValidationException::withMessages([
                    'actual_quantities' =>
                        'تنوع واردشده متعلق به این کالا نیست؛ هیچ تغییری اعمال نشد.',
                ]);
            }
        }
    }

    /** Reject writes to a child draft that has been superseded by a consolidated count. */
    private function assertNotSuperseded(StockCountDocument $document): void
    {
        abort_if((bool) $document->superseded_by_id, 409,
            'این پیش‌نویس در سند انبارگردانی تجمیع شده است؛ از سند اصلی استفاده کنید.');
    }

    /** Bind edits/finalization to the exact snapshot the user reviewed. */
    private function assertExpectedReview(StockCountDocument $document, array $payload): void
    {
        if (array_key_exists('expected_review_token', $payload)
            && ! hash_equals($this->reviewToken($document), (string) $payload['expected_review_token'])) {
            abort(409, 'این پیش‌نویس پس از بازشدن صفحه تغییر کرده است؛ سند را دوباره باز کنید. هیچ شمارشی اعمال نشد.');
        }
    }

    private function assertCountableProduct(Product $product): void
    {
        if (
            $product->is_bundle
            && $product->bundle_stock_mode === 'automatic'
        ) {
            throw ValidationException::withMessages([
                'product_id' =>
                    'موجودی بستهٔ خودکار از قطعات آن محاسبه می‌شود؛ قطعات را انبارگردانی کنید.',
            ]);
        }
    }
    private function lockOrCreateStock(int $warehouseId,int $productId,int $variantId,bool $lock): WarehouseStock { $q=WarehouseStock::query()->where('warehouse_id',$warehouseId)->where('product_id',$productId)->where('product_variant_id',$variantId); if($lock)$q->lockForUpdate(); $s=$q->first(); return $s ?: WarehouseStock::create(['warehouse_id'=>$warehouseId,'product_id'=>$productId,'product_variant_id'=>$variantId,'quantity'=>0]); }
    private function refreshSummary(StockCountDocument $document): void { $allItems=$document->items()->get(); $items=($document->type ?? 'product')==='category' ? $allItems->whereNotNull('actual_quantity') : $allItems; $actualTotal=0;$inc=0;$dec=0;$counted=0;$zero=0;$incC=0;$decC=0; foreach($items as $i){$a=$i->actual_quantity; if($a===null)continue; $counted++; $final=(int)$a; if($final===0)$zero++; $actualTotal+=$final; $d=$final-(int)$i->expected_physical_at_start; if($d>0){$inc+=$d;$incC++;} if($d<0){$dec+=abs($d);$decC++;}} $variantCount=($document->type ?? 'product')==='category' ? $counted : $allItems->count(); $document->update(['variants_count'=>$variantCount,'counted_count'=>$counted,'zeroed_count'=>$zero,'increased_count'=>$incC,'decreased_count'=>$decC,'total_before'=>(int)$items->sum('expected_physical_at_start'),'total_actual'=>$actualTotal,'total_increase'=>$inc,'total_decrease'=>$dec]); }
    private function addHistory(int $documentId,string $actionType,mixed $oldValue,mixed $newValue,?string $description,int $userId): void { StockCountDocumentHistory::create(['document_id'=>$documentId,'action_type'=>$actionType,'old_value'=>$oldValue,'new_value'=>$newValue,'description'=>$description,'done_by'=>$userId,'done_at'=>now()]); }
    private function nextDocumentNumber(): string
    {
        $prefix = 'STC-'.now('Asia/Tehran')->format('Ymd').'-';
        // The warehouse row is the sequence mutex. A locking read is essential:
        // MySQL REPEATABLE READ may already hold an older snapshot before waiting.
        $last = StockCountDocument::query()->where('document_number', 'like', $prefix.'%')
            ->orderByDesc('id')->lockForUpdate()->value('document_number');
        $sequence = $last ? (int) substr($last, strlen($prefix)) : 0;
        return $prefix.str_pad((string) ($sequence + 1), 4, '0', STR_PAD_LEFT);
    }
}
