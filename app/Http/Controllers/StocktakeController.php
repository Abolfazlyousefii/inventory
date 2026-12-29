<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockCountDocument;
use App\Exceptions\StockCountFinalizeValidationException;
use App\Services\StockCountDocumentService;
use App\Services\WarehouseStockFlowReportService;
use App\Services\StocktakeLegacyArchiveService;
use App\Services\StocktakeCatalogWarnings;
use App\Services\StocktakeRequestService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StocktakeController extends Controller
{
    public function __construct(private readonly StockCountDocumentService $service) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'], 'document_number' => ['nullable', 'string', 'max:100'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'status' => ['nullable', Rule::in(['draft', 'finalized', 'cancelled'])],
            'date_from' => ['nullable', 'string', 'max:10'], 'date_to' => ['nullable', 'string', 'max:10'],
        ]);
        // Hide superseded child drafts from the active archive; preserve database records and stock history.
        $query = StockCountDocument::query()->whereNull('superseded_by_id')->with(['warehouse','product','creator'])->withCount('items');
        if (! empty($filters['status'])) $query->where('status', $filters['status']);
        if (! empty($filters['warehouse_id'])) $query->where('warehouse_id', $filters['warehouse_id']);
        $normalize = fn ($value) => strtr(trim($value), ['ي'=>'ی','ك'=>'ک','۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
        if (! empty($filters['document_number'])) $query->where('document_number', 'like', '%'.$normalize($filters['document_number']).'%');
        if ($term = $normalize($filters['q'] ?? '')) {
            $term = '%'.$term.'%';
            $query->where(function ($search) use ($term) {
                $search->where('document_number', 'like', $term)
                    ->orWhereRaw("REPLACE(REPLACE(description, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$term])
                    ->orWhereHas('product', fn ($q) => $q->whereRaw("REPLACE(REPLACE(name, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$term]))
                    ->orWhereHas('creator', fn ($q) => $q->withoutArchived()->whereRaw("REPLACE(REPLACE(name, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$term]));
            });
        }
        $dates = [];
        foreach (['date_from'=>'>=', 'date_to'=>'<='] as $key=>$operator) {
            if (! empty($filters[$key])) {
                $dates[$key] = \App\Support\JalaliDate::toGregorianDate($filters[$key]);
                if (! $dates[$key]) throw \Illuminate\Validation\ValidationException::withMessages([$key=>'تاریخ شمسی معتبر وارد کنید.']);
                $query->whereDate('document_date', $operator, $dates[$key]);
            }
        }
        if (isset($dates['date_from'], $dates['date_to']) && $dates['date_from'] > $dates['date_to']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['date_to'=>'تاریخ پایان باید بعد از تاریخ شروع باشد.']);
        }

        // Preserve the original individual-document JSON API contract.
        if ($request->expectsJson()) {
            return response()->json(
                (clone $query)->with(['warehouse','product','category','creator'])
                    ->withCount('items')->latest('id')->paginate(15)->withQueryString()
            );
        }

        // Pagination runs over logical archive entries, so a 25-document historical
        // category count occupies ONE row and cannot leak onto subsequent pages.
        // Explicit text/number searches keep the old per-document semantics.
        $headers = (clone $query)->latest('id')->get(['id', 'status']);
        $groupByDocument = [];
        if (empty($filters['q']) && empty($filters['document_number'])) {
            $visibleIds = array_fill_keys($headers->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
            foreach (app(StocktakeLegacyArchiveService::class)->eligibleGroups() as $group) {
                if (count(array_intersect_key(array_fill_keys($group->child_document_ids, true), $visibleIds))
                    !== count($group->child_document_ids)) {
                    continue; // Never show a partial group under an archive filter.
                }
                foreach ($group->child_document_ids as $id) {
                    $groupByDocument[$id] = $group;
                }
            }
        }

        $descriptors = collect();
        $seenGroups = [];
        foreach ($headers as $document) {
            $group = $groupByDocument[(int) $document->id] ?? null;
            if ($group) {
                if (! isset($seenGroups[$group->batch_id])) {
                    $descriptors->push(['kind'=>'group', 'group'=>$group, 'status'=>$group->status]);
                    $seenGroups[$group->batch_id] = true;
                }
            } else {
                $descriptors->push(['kind'=>'document', 'id'=>(int) $document->id, 'status'=>$document->status]);
            }
        }

        // Completed counts remain visible before unfinished drafts in the unfiltered
        // archive. Preserve all records, the status filters, and newest-first order
        // within each status. This changes presentation only, never stock or status.
        $statusRank = ['finalized' => 0, 'draft' => 1, 'cancelled' => 2];
        $sortId = static fn (array $entry): int => $entry['kind'] === 'group'
            ? (int) $entry['group']->sort_id : (int) $entry['id'];
        $descriptors = $descriptors->sort(static function (array $left, array $right) use ($statusRank, $sortId): int {
            $byStatus = ($statusRank[$left['status']] ?? 3) <=> ($statusRank[$right['status']] ?? 3);

            return $byStatus !== 0 ? $byStatus : $sortId($right) <=> $sortId($left);
        })->values();

        $perPage = 15;
        $page = max(1, (int) $request->query('page', 1));
        $current = $descriptors->forPage($page, $perPage)->values();
        $ids = $current->where('kind', 'document')->pluck('id')->all();
        $originals = $ids === [] ? collect() : StockCountDocument::query()
            ->with(['warehouse','product','category','creator'])->withCount('items')
            ->whereIntegerInRaw('id', $ids)->get()->keyBy('id');
        $rows = $current->map(fn ($entry) => $entry['kind'] === 'group'
            ? $entry['group'] : $originals->get($entry['id']))->filter()->values();

        $documents = new LengthAwarePaginator($rows, $descriptors->count(), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);
        $summary = [
            'total' => $descriptors->count(),
            'finalized' => $descriptors->where('status', 'finalized')->count(),
            'draft' => $descriptors->where('status', 'draft')->count(),
            'cancelled' => $descriptors->where('status', 'cancelled')->count(),
            // These are the original physical stock changes; do not re-apply or double-count them.
            'increase' => (int) (clone $query)->where('status', 'finalized')->sum('total_increase'),
            'decrease' => (int) (clone $query)->where('status', 'finalized')->sum('total_decrease'),
        ];
        $warehouses = \App\Models\Warehouse::query()->orderBy('name')->get(['id','name']);
        return view('stocktake.index', compact('documents','summary','filters','warehouses'));
    }

    public function create(Request $request)
    {
        $previousProductId = $request->old('product_id');
        $previousProduct = is_scalar($previousProductId) && ctype_digit((string) $previousProductId)
            ? Product::query()->find((int) $previousProductId, ['id', 'name'])
            : null;

        return view('stocktake.form', ['mode'=>'create','document'=>null,'previousProduct'=>$previousProduct,'centralWarehouse'=>$this->service->centralWarehouse(),'rootCategories'=>Category::query()->whereNull('parent_id')->orderBy('name')->get()]);
    }

    /**
     * Category-wide counting workspace. Counts are saved into one scoped
     * category document; stock changes only after explicit finalization.
     */
    public function categoryWorkspace(Request $request)
    {
        return app(CategoryStocktakeController::class)->create($request);
    }

    public function categoryVariants(
        Request $request,
        \App\Services\StocktakeCategoryWorkspaceService $browser
    ) {
        $validated = $request->validate([
            'category_id' => ['required','integer','exists:categories,id'],
            'document_id' => ['nullable','integer','exists:stock_count_documents,id'],
            'after_id' => ['nullable','integer','min:0'],
            'limit' => ['nullable','integer','min:1','max:100'],
            'q' => ['nullable','string','max:80'],
        ]);

        $document = ! empty($validated['document_id'])
            ? StockCountDocument::query()->findOrFail((int) $validated['document_id'])
            : null;
        if ($document) {
            abort_unless($document->type === 'category'
                && (int) $document->category_id === (int) $validated['category_id'], 404);
        }

        $payload = $browser->rows(
            (int) $validated['category_id'],
            (int) ($validated['after_id'] ?? 0),
            (int) ($validated['limit'] ?? \App\Services\StocktakeCategoryWorkspaceService::PAGE_SIZE),
            trim((string) ($validated['q'] ?? '')),
            $document,
        );
        $warnings = app(StocktakeCatalogWarnings::class)->forVariants(array_column($payload['rows'], 'variant_id'));
        $payload['rows'] = array_map(fn (array $row) => $row + ['catalog_warnings' => $warnings[$row['variant_id']] ?? []], $payload['rows']);

        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        return app(StocktakeRequestService::class)->run($request, 'product_create', fn () => $this->storeProduct($request));
    }

    private function storeProduct(Request $request)
    {
        $data = $this->validatedPayload($request, false);
        $data['prevent_duplicate_draft'] = $request->filled('request_id');
        $document = $this->service->createProductDraft($data, (int) auth()->id());
        if ($request->expectsJson()) {
            return $this->productDraftResponse($document, 201);
        }

        return redirect()->route('stock-count-documents.edit', $document)->with('success', 'پیش‌نویس سند انبارگردانی محصولی ذخیره شد.');
    }

    public function storeCategoryDrafts(Request $request)
    {
        $operation = $request->boolean('autosave') ? 'category_save' : 'drafts';
        return app(StocktakeRequestService::class)->run($request, $operation, fn () => $this->performStoreCategoryDrafts($request));
    }

    public function requestStatus(Request $request, string $requestId)
    {
        return app(\App\Services\StocktakeRequestService::class)->status($request, $requestId);
    }

    private function performStoreCategoryDrafts(Request $request)
    {
        \App\Support\StocktakeCountInput::request($request);
        $request->merge(['document_date' => now('Asia/Tehran')->toDateString()]);
        $data = $request->validate([
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'document_date' => ['required', 'date'],
            'review_conflicts' => ['sometimes', 'boolean'],
            'products' => ['required', 'array', 'min:1', 'max:500'],
            'products.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'products.*.document_id' => ['nullable', 'integer', 'distinct', 'exists:stock_count_documents,id'],
            'products.*.expected_review_token' => ['nullable', 'string', 'size:64'],
            'products.*.recount_confirmed' => ['sometimes', 'boolean'],
            'products.*.actual_quantities' => ['nullable', 'array', 'max:5000'],
            'products.*.actual_quantities.*' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'products.*.notes' => ['nullable', 'array', 'max:5000'],
            'products.*.notes.*' => ['nullable', 'string', 'max:1000'],
        ], \App\Support\StocktakeCountInput::messages());

        $modern = $request->filled('request_id') || $request->hasHeader('Idempotency-Key');
        $reviewConflicts = $modern && ! empty($data['review_conflicts']);
        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $modern, $reviewConflicts) {
            app(\App\Services\InventoryCountFreezeService::class)->fence();
            $categoryIds = Category::selfAndDescendantIds((int) $data['category_id']);
            $products = Product::query()->whereIn('id', array_column($data['products'], 'product_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $warehouseId = $this->service->centralWarehouse()->id;
            $documents = [];
            $conflicts = [];
            foreach ($data['products'] as $index => $entry) {
                $product = $products->get((int) $entry['product_id']);
                if (! $product || ! in_array((int) $product->category_id, $categoryIds, true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "products.$index.product_id" => 'کالا خارج از دسته انتخابی است؛ هیچ پیش‌نویسی ذخیره نشد.',
                    ]);
                }
                $variantIds = $product->variants()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
                foreach (['actual_quantities', 'notes'] as $field) {
                    foreach (array_keys($entry[$field] ?? []) as $variantId) {
                        if (! ctype_digit((string) $variantId) || ! in_array((int) $variantId, $variantIds, true)) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                "products.$index.$field" => 'تنوع واردشده متعلق به این کالا نیست.',
                            ]);
                        }
                    }
                }
                $payload = $entry + ['document_date' => $data['document_date'], 'description' => 'انبارگردانی از نمای دسته‌ای'];
                $recount = ! empty($entry['recount_confirmed']);
                if ($recount) {
                    abort_unless($reviewConflicts && ! empty($entry['document_id']) && ! empty($entry['expected_review_token']), 422,
                        'پیش از جایگزینی، شمارش و شمارهٔ پیش‌نویس را بررسی کنید.');
                }

                if (! empty($entry['document_id'])) {
                    $document = StockCountDocument::query()->lockForUpdate()->findOrFail($entry['document_id']);
                    if ((int) $document->product_id !== (int) $product->id || (int) $document->warehouse_id !== (int) $warehouseId || $document->type !== 'product') {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "products.$index.document_id" => 'سند باید پیش‌نویس همین محصول باشد.',
                        ]);
                    }
                    if ($document->status !== 'draft' || $document->superseded_by_id !== null) {
                        if ($reviewConflicts) {
                            $conflicts[] = $this->categoryDraftConflict($product, $this->activeProductDrafts($product->id, $warehouseId), 'closed');
                            continue;
                        }
                        abort(409, 'پیش‌نویس انتخاب‌شده دیگر قابل ویرایش نیست.');
                    }
                    if ($recount) {
                        $openDrafts = $this->activeProductDrafts($product->id, $warehouseId);
                        if ($openDrafts->count() !== 1) {
                            $conflicts[] = $this->categoryDraftConflict($product, $openDrafts, 'existing');
                            continue;
                        }
                    }
                    $token = $modern ? $this->service->reviewToken($document) : '';
                    $stale = $modern && ! hash_equals($token, (string) ($entry['expected_review_token'] ?? ''));
                    $changedVariants = $reviewConflicts && ! $recount && $document->items()
                        ->orderBy('product_variant_id')->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all() !== $variantIds;
                    if ($reviewConflicts && ($stale || $changedVariants)) {
                        $conflicts[] = $this->categoryDraftConflict($product, collect([$document]), 'changed', $token);
                        continue;
                    }
                    if ($stale) {
                        abort(409, 'شمارش این محصول در صفحهٔ دیگری تغییر کرده است؛ قبل از ذخیره نسخهٔ جدید را بازیابی کنید.');
                    }
                    $document = $recount
                        ? $this->service->recountProductDraft($document, $payload, (int) auth()->id())
                        : $this->service->updateProductDraft($document, $payload, (int) auth()->id());
                } else {
                    $openDrafts = $this->activeProductDrafts($product->id, $warehouseId);
                    if ($openDrafts->isNotEmpty()) {
                        if ($reviewConflicts) {
                            $conflicts[] = $this->categoryDraftConflict($product, $openDrafts, 'existing');
                            continue;
                        }
                        abort(409, 'برای این کالا پیش‌نویس ذخیره‌شده وجود دارد؛ از آرشیو، ادامه شمارش قبلی را باز کنید. هیچ سند تکراری ساخته نشد.');
                    }
                    $document = $this->service->createProductDraft($payload, (int) auth()->id());
                }
                $documents[] = [
                    'product_id' => (int) $product->id, 'product_name' => $product->name,
                    'document_id' => (int) $document->id, 'document_number' => $document->document_number,
                    'edit_url' => route('stock-count-documents.edit', $document),
                    'counted_count' => (int) $document->counted_count, 'variants_count' => (int) $document->variants_count,
                    'total_before' => (int) $document->total_before, 'total_actual' => (int) $document->total_actual,
                    'total_increase' => (int) $document->total_increase, 'total_decrease' => (int) $document->total_decrease,
                    'review_token' => $this->service->reviewToken($document),
                ];
            }
            return compact('documents', 'conflicts');
        }, 3);

        return response()->json($result + ['message' => $result['conflicts'] === []
            ? 'پیش‌نویس‌ها ذخیره شدند.'
            : 'اقلام بدون تداخل ذخیره شدند. پیش‌نویس‌های دارای تداخل را در همین صفحه بررسی کنید.'])
            ->header('Cache-Control', 'private, no-store');
    }

    private function activeProductDrafts(int $productId, int $warehouseId): \Illuminate\Support\Collection
    {
        return StockCountDocument::query()->where('product_id', $productId)->where('warehouse_id', $warehouseId)
            ->where('type', 'product')->where('status', 'draft')->whereNull('superseded_by_id')
            ->orderByDesc('id')->lockForUpdate()->get();
    }

    private function categoryDraftConflict(Product $product, \Illuminate\Support\Collection $drafts, string $reason, ?string $token = null): array
    {
        $draft = $drafts->count() === 1 ? $drafts->first() : null;

        return [
            'product_id' => (int) $product->id,
            'product_name' => $product->name,
            'reason' => $reason,
            'drafts' => $drafts->map(fn (StockCountDocument $entry) => [
                'id' => (int) $entry->id,
                'number' => $entry->document_number,
                'date' => \App\Support\JalaliDate::date($entry->document_date),
                'url' => route('stock-count-documents.edit', $entry, false),
            ])->values()->all(),
            'review_token' => $draft ? ($token ?? $this->service->reviewToken($draft)) : null,
            'previous_counts' => $draft ? $draft->items()->whereNotNull('actual_quantity')->orderBy('product_variant_id')
                ->get(['product_variant_id', 'variant_name_snapshot', 'sku_snapshot', 'actual_quantity'])
                ->map(fn ($row) => [
                    'id' => (int) $row->product_variant_id,
                    'name' => $row->variant_name_snapshot,
                    'sku' => $row->sku_snapshot,
                    'count' => (int) $row->actual_quantity,
                ])->all() : [],
        ];
    }

    public function finalizeCategory(Request $request)
    {
        return app(\App\Services\StocktakeRequestService::class)->run($request, 'finalize', fn () => $this->performFinalizeCategory($request));
    }

    private function performFinalizeCategory(Request $request)
    {
        $data = $request->validate([
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'document_ids' => ['required', 'array', 'min:1', 'max:500'],
            'document_ids.*' => ['required', 'integer', 'distinct', 'exists:stock_count_documents,id'],
            'review_tokens' => ['required', 'array', 'min:1', 'max:500'],
            'review_tokens.*' => ['required', 'string', 'size:64'],
        ]);

        try {
            $result = \App\Support\ReservationSideEffects::transaction(function () use ($data) {
                $categories = Category::selfAndDescendantIds((int) $data['category_id']);
                $documents = StockCountDocument::query()->whereIn('id', $data['document_ids'])
                    ->with('product')->orderBy('id')->lockForUpdate()->get();
                $productIds = [];
                foreach ($documents as $document) {
                    if ($document->status !== 'draft' || $document->type !== 'product'
                        || ! $document->product || ! in_array((int) $document->product->category_id, $categories, true)
                        || in_array((int) $document->product_id, $productIds, true)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'document_ids' => 'همه اسناد باید پیش‌نویس محصولات متفاوتِ همین دسته باشند؛ هیچ موجودی تغییر نکرد.',
                        ]);
                    }
                    $productIds[] = (int) $document->product_id;
                    $token = (string) ($data['review_tokens'][$document->id] ?? '');
                    if ($token === '' || ! hash_equals($this->service->reviewToken($document), $token)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'review_tokens' => 'شمارش ذخیره‌شدهٔ «'.$document->product->name.'» پس از بررسی تغییر کرده است؛ پیش‌نویس‌ها را دوباره بررسی کنید. هیچ موجودی تغییر نکرد.',
                        ]);
                    }
                }
                if ($documents->count() !== count($data['document_ids'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['document_ids' => 'فهرست اسناد تغییر کرده است؛ دوباره بررسی کنید.']);
                }
                $result = [];
                foreach ($documents as $document) {
                    try {
                        $finalized = $this->service->finalize($document, (int) auth()->id(), false);
                    } catch (StockCountFinalizeValidationException $exception) {
                        throw new StockCountFinalizeValidationException(
                            'کالای «'.$document->product->name.'»: '.$exception->getMessage(),
                            array_map(fn ($conflict) => $conflict + [
                                'document_id' => (int) $document->id, 'product_name' => $document->product->name,
                            ], $exception->conflicts()),
                        );
                    }
                    $result[] = ['document_id' => (int) $finalized->id, 'product_id' => (int) $finalized->product_id,
                        'view_url' => route('stock-count-documents.view', $finalized)];
                }
                return $result;
            });
        } catch (StockCountFinalizeValidationException $exception) {
            return response()->json([
                'message' => 'ثبت نهایی یکجا انجام نشد؛ هیچ‌کدام از اسناد اعمال نشدند.',
                'errors' => ['finalize' => [$exception->getMessage()]], 'conflicts' => $exception->conflicts(),
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['documents' => $result, 'message' => 'همهٔ اسناد بررسی‌شده یکجا نهایی شدند و موجودی اصلاح شد.'])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, StockCountDocument $stockCountDocument)
    {
        if (! $request->expectsJson() && $request->boolean('print')) {
            abort_unless($stockCountDocument->status === 'finalized', 404);

            return $this->printDocument($stockCountDocument, $request->boolean('all_rows'));
        }
        if ($stockCountDocument->type === 'category') {
            return app(CategoryStocktakeController::class)->review($stockCountDocument);
        }
        if ($request->expectsJson()) {
            $stockCountDocument->load(['warehouse','product','items.variant','creator','updater','finalizer','canceller','history.doer']);

            return response()->json($stockCountDocument);
        }

        $stockCountDocument->load([
            'warehouse',
            'product',
            'items' => fn ($items) => $items->where('actual_quantity', '>', 0)->with('variant'),
        ]);

        return view('stocktake.show', ['document' => $stockCountDocument]);
    }
    public function view(Request $request, StockCountDocument $stockCountDocument) { return $this->show($request, $stockCountDocument); }

    private function printDocument(StockCountDocument $document, bool $allRows)
    {
        $document->load(['warehouse:id,name', 'product:id,name', 'category:id,name', 'creator:id,name']);
        $counted = $document->items()->whereNotNull('actual_quantity');
        $rows = (clone $counted)->when(! $allRows, fn ($query) => $query->where(function ($query) {
            $query->where('actual_quantity', '>', 0)->orWhere('difference_quantity', '!=', 0);
        }))->orderBy('product_name_snapshot')->orderBy('id')->get();
        $omittedRows = $allRows ? 0 : $counted->count() - $rows->count();

        return response()->view('stocktake.document-print', compact('document', 'rows', 'allRows', 'omittedRows'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function edit(StockCountDocument $stockCountDocument)
    {
        if ($stockCountDocument->type === 'category') {
            return app(CategoryStocktakeController::class)->edit($stockCountDocument);
        }
        if ($stockCountDocument->status !== 'draft') return redirect()->route('stock-count-documents.view', $stockCountDocument);
        $stockCountDocument->load(['warehouse','product']);
        return view('stocktake.form', ['mode'=>'edit','document'=>$stockCountDocument,'reviewToken'=>$this->service->reviewToken($stockCountDocument),'centralWarehouse'=>$this->service->centralWarehouse(),'rootCategories'=>Category::query()->whereNull('parent_id')->orderBy('name')->get()]);
    }

    public function update(Request $request, StockCountDocument $stockCountDocument)
    {
        return app(StocktakeRequestService::class)->run($request, 'product_update', fn () => $this->updateProduct($request, $stockCountDocument));
    }

    private function updateProduct(Request $request, StockCountDocument $stockCountDocument)
    {
        abort_unless($stockCountDocument->type === 'product', 404);
        if ($request->filled('request_id')) {
            $request->validate(['expected_review_token' => ['required', 'string', 'size:64']]);
        }
        $request->merge(['document_date' => $stockCountDocument->document_date?->format('Y-m-d')
            ?? now('Asia/Tehran')->toDateString()]);
        $data = $this->validatedPayload($request, true);
        $updated = $this->service->updateProductDraft($stockCountDocument, $data, (int) auth()->id());
        if ($request->expectsJson()) {
            return $this->productDraftResponse($updated);
        }

        return redirect()->route('stock-count-documents.edit', $updated)->with('success', 'پیش‌نویس ذخیره شد.');
    }

    private function productDraftResponse(StockCountDocument $document, int $status = 200)
    {
        return response()->json([
            'document_id' => (int) $document->id,
            'document_number' => $document->document_number,
            'edit_url' => route('stock-count-documents.edit', $document),
            'update_url' => route('stock-count-documents.update', $document),
            'review_token' => $this->service->reviewToken($document),
            'counted_count' => (int) $document->counted_count,
            'variants_count' => (int) $document->variants_count,
            'message' => 'پیش‌نویس محصول ذخیره شد؛ موجودی مرکزی تغییری نکرد.',
        ], $status)->header('Cache-Control', 'private, no-store');
    }

    public function finalize(Request $request, StockCountDocument $stockCountDocument)
    {
        $request->merge(['document_date' => $stockCountDocument->document_date?->format('Y-m-d')
            ?? now('Asia/Tehran')->toDateString()]);
        try {
            $finalized = $this->service->finalize($stockCountDocument, (int) auth()->id(), true, $this->validatedPayload($request, true));
        } catch (StockCountFinalizeValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'امکان ثبت نهایی سند وجود ندارد.',
                    'errors' => [

                        'finalize' => [
                            'امکان نهایی‌سازی انبارگردانی وجود ندارد. موجودی، رزرو فعال، سهم سبد، رزرو سایت، تنوع‌های کالا یا مقدار شمارش‌شده نیازمند بازبینی است. لطفاً مغایرت‌های مشخص‌شده را بررسی کنید.',
                        ],
                    ],
                    'conflicts' => $exception->conflicts(),
                ], 422);
            }

            return redirect()
                ->back()
                ->withInput()
                ->withErrors([
                    'finalize' => $exception->getMessage(),
                ], 'stock_count_finalize')
                ->with('stock_count_conflicts', $exception->conflicts());
        }

        return redirect()->route('stock-count-documents.view', $finalized)->with('success', 'سند انبارگردانی محصولی اعمال شد.');
    }

    public function cancel(Request $request, StockCountDocument $stockCountDocument)
    {
        $this->service->cancel($stockCountDocument, (int) auth()->id(), $request->input('cancel_reason'));
        return back()->with('success', 'پیش‌نویس لغو شد.');
    }

    public function subcategories(Request $request)
    {
        $data = $request->validate(['category_id'=>['required','integer','exists:categories,id']]);
        $ids = Category::selfAndDescendantIds((int)$data['category_id']);
        return Category::query()->whereIn('id',$ids)->where('id','<>',(int)$data['category_id'])->orderBy('name')->get(['id','name']);
    }

    public function products(Request $request)
    {
        $data = $request->validate(['category_id'=>['nullable','integer','exists:categories,id'],'subcategory_id'=>['nullable','integer','exists:categories,id'],'q'=>['nullable','string']]);
        $cat = $data['subcategory_id'] ?? $data['category_id'] ?? null;
        $q = Product::query()->orderBy('name')->limit(30);
        if ($cat) $q->whereIn('category_id', Category::selfAndDescendantIds((int)$cat));
        if ($s=$request->input('q')) $q->where(fn($x)=>$x->where('name','like','%'.$s.'%')->orWhere('sku','like','%'.$s.'%')->orWhere('code','like','%'.$s.'%')->orWhere('barcode','like','%'.$s.'%')->orWhere('short_barcode','like','%'.$s.'%'));
        return $q->get(['id','name','sku','code','barcode']);
    }

    public function variants(Request $request, Product $product)
    {
        $data = $request->validate(['page'=>['nullable','integer','min:1'],'limit'=>['nullable','integer','min:1','max:200'],'q'=>['nullable','string'],'document_id'=>['nullable','integer','exists:stock_count_documents,id']]);
        $document = !empty($data['document_id']) ? StockCountDocument::query()->find((int)$data['document_id']) : null;
        if ($document) {
            abort_unless($document->type === 'product' && (int) $document->product_id === (int) $product->id, 404);
        }
        $payload = $this->service->variantsPage($product->id, $document, (int)($data['page'] ?? 1), (int)($data['limit'] ?? 100), $data['q'] ?? null);
        if (! $document && (int) ($data['page'] ?? 1) === 1) {
            $existingDraft = StockCountDocument::query()->where('type', 'product')
                ->where('product_id', $product->id)->where('status', 'draft')->whereNull('superseded_by_id')->latest('id')->first(['id']);
            if ($existingDraft) {
                $payload['meta']['draft_url'] = route('stock-count-documents.edit', $existingDraft, false);
            }
        }

        // Display-only figures. Do not alter expected_physical, active_reserved
        // or actual_physical: final stock count calculations remain unchanged.
        $pageVariantIds = array_column($payload['data']->all(), 'variant_id');
        $queue = app(WarehouseStockFlowReportService::class)->collectionQueueByVariantIds($pageVariantIds);
        $bundleMemberships = app(\App\Services\StocktakeBundleMembershipService::class)
            ->countsByComponent($pageVariantIds);
        $warnings = app(StocktakeCatalogWarnings::class)->forVariants($pageVariantIds);
        $payload['data'] = $payload['data']->map(static function (array $row) use ($queue, $bundleMemberships, $warnings): array {
            $amount = $queue->get($row['variant_id']);
            $pending = (int) ($amount->pending_collection ?? 0);
            $received = (int) ($amount->warehouse_received ?? 0);
            $collecting = (int) ($amount->collecting ?? 0);
            return $row + [
                'catalog_warnings' => $warnings[$row['variant_id']] ?? [],
                'pending_collection' => $pending,
                'warehouse_received' => $received,
                'collecting' => $collecting,
                'queue_total' => $pending + $received + $collecting,
                'bundle_memberships' => (int) $bundleMemberships->get((int) $row['variant_id'], 0),
            ];
        });

        return response()->json($payload)->header('Cache-Control','private, no-store');
    }

    public function systemQuantity(Request $request) { abort(410, 'برای انبارگردانی محصولی از endpoint دریافت تنوع‌ها استفاده کنید.'); }

    private function validatedPayload(Request $request, bool $editing): array
    {
        // Keep large product counts within the host's limit on form fields.
        if ($request->has('actual_quantities_json')) {
            $encoded = $request->input('actual_quantities_json');
            $quantities = is_string($encoded) ? json_decode($encoded) : null;
            if (! $quantities instanceof \stdClass) {
                throw ValidationException::withMessages([
                    'actual_quantities' => 'ارسال شمارش کامل نشد. دوباره برای ذخیره تلاش کنید.',
                ]);
            }
            $request->merge(['actual_quantities' => (array) $quantities]);
            $request->request->remove('actual_quantities_json');
        }

        \App\Support\StocktakeCountInput::request($request);
        if (! $editing) $request->merge(['document_date' => now('Asia/Tehran')->toDateString()]);
        return $request->validate([
            'product_id' => [$editing ? 'nullable' : 'required', 'integer', 'exists:products,id'],
            'document_date' => ['required', 'date'], 'description' => ['nullable','string','max:2000'],
            'expected_review_token' => ['sometimes', 'required', 'string', 'size:64'],
            'actual_quantities' => ['nullable','array'], 'actual_quantities.*' => ['nullable','integer','min:0','max:2147483647'],
            'notes' => ['nullable','array'], 'notes.*' => ['nullable','string','max:1000'],
        ], \App\Support\StocktakeCountInput::messages() + [
            'product_id.required' => 'کالا به همراه شمارش ارسال نشد. کالا را انتخاب کنید و دوباره پیش‌نویس را ذخیره کنید.',
            'product_id.exists' => 'کالای انتخاب‌شده پیدا نشد. کالا را دوباره انتخاب کنید.',
        ]);
    }
}
