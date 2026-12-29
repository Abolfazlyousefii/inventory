<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\PriceChangeDocument;
use App\Models\PriceChangeDocumentItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\PriceChangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class PriceChangeDocumentController extends Controller
{
    public function __construct(private readonly PriceChangeService $service)
    {
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::in(array_keys(PriceChangeDocument::statusLabels()))],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'date_from' => ['nullable', 'string', 'max:10'], 'date_to' => ['nullable', 'string', 'max:10'],
        ]);
        $query = PriceChangeDocument::query()->with('createdBy:id,name');
        $categories = Category::query()->orderBy('name')->get(['id', 'name', 'parent_id'])->keyBy('id');
        $path = function ($id) use ($categories): string {
            $names = []; $seen = [];
            while ($id && isset($categories[$id]) && ! isset($seen[$id])) {
                $seen[$id] = true; array_unshift($names, $categories[$id]->name); $id = $categories[$id]->parent_id;
            }
            return implode(' / ', $names);
        };
        $categoryOptions = $categories->map(fn ($c) => ['id' => $c->id, 'name' => $path($c->id)])->values();
        if (! empty($filters['category_id'])) {
            $ids = Category::selfAndDescendantIds((int) $filters['category_id']);
            $query->whereIn('scope_payload->category_id', $ids);
        }
        if (! empty($filters['status'])) $query->where('status', $filters['status']);
        foreach (['date_from' => '>=', 'date_to' => '<='] as $key => $operator) {
            if (! empty($filters[$key])) {
                $date = \App\Support\JalaliDate::toGregorianDate($filters[$key]);
                if (! $date) throw ValidationException::withMessages([$key => 'تاریخ شمسی معتبر وارد کنید.']);
                $query->where('created_at', $operator, $date . ($key === 'date_from' ? ' 00:00:00' : ' 23:59:59'));
            }
        }
        if ($q = trim($filters['q'] ?? '')) {
            $normalize = fn ($text) => strtr($text, ['ي' => 'ی', 'ك' => 'ک', '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
            $term = '%' . $normalize($q) . '%';
            $query->where(function ($search) use ($term, $q, $categories, $normalize) {
                foreach (['code', 'title', 'note'] as $field) $search->orWhereRaw("REPLACE(REPLACE($field, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$term]);
                $search->orWhereHas('items', fn ($items) => $items->whereRaw("REPLACE(REPLACE(product_name_snapshot, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$term]));
                $search->orWhereHas('createdBy', fn ($users) => $users->withoutArchived()->whereRaw("REPLACE(REPLACE(name, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$term]));
                $matched = $categories->filter(fn ($c) => str_contains($normalize($c->name), $normalize($q)))->keys()->all();
                if ($matched) $search->orWhereIn('scope_payload->category_id', $matched)->orWhereIn('scope_payload->root_category_id', $matched);
            });
        }
        $stats = ['total' => (clone $query)->count(), 'draft' => (clone $query)->where('status', 'draft')->count(),
            'applied' => (clone $query)->where('status', 'applied')->count(), 'today' => (clone $query)->whereDate('created_at', today())->count()];
        $documents = $query->latest('id')->paginate(15)->withQueryString();
        $productIds = $documents->map(fn ($d) => $d->scope_payload['product_id'] ?? null)->filter()->unique();
        $products = Product::query()->whereIn('id', $productIds)->pluck('name', 'id');
        foreach ($documents as $document) {
            $document->archive_category = $path($document->scope_payload['category_id'] ?? null) ?: 'دسته‌بندی نامشخص';
            $document->archive_product = $products[$document->scope_payload['product_id'] ?? 0] ?? null;
        }
        return view('products.price-changes.index', compact('documents', 'stats', 'filters', 'categoryOptions'));
    }

    public function create(): View
    {
        $rootCategories = Category::query()->whereNull('parent_id')->orderBy('name')->get(['id', 'name', 'code', 'parent_id']);
        $selectedProduct = old('product_id')
            ? Product::query()->find(old('product_id'), ['id', 'name', 'code', 'sku', 'category_id'])
            : null;

        return view('products.price-changes.create', compact('rootCategories', 'selectedProduct'));
    }

    public function preview(Request $request): JsonResponse
    {
        try {
            $payload = $this->validatedPayload($request, requireChange: true);
            // Return the complete scope so the client can see every invalid
            // variant, not just the first page, while calculating the summary
            // from the exact same collection.
            $preview = $this->service->buildPreview($payload);
            $valid = $preview->where('status', PriceChangeDocumentItem::STATUS_VALID);
            $oldTotal = (int) $valid->sum('old_price');
            $newTotal = (int) $valid->sum('new_price');
            $summary = [
                'products_count' => $preview->pluck('product_id')->unique()->count(),
                'variants_count' => $preview->count(),
                'valid_count' => $valid->count(),
                'errors_count' => $preview->count() - $valid->count(),
                'old_total' => $oldTotal,
                'new_total' => $newTotal,
                'average_percent' => $oldTotal > 0 ? round((($newTotal - $oldTotal) / $oldTotal) * 100, 2) : null,
                'large_scope_warning' => $preview->count() > 500,
            ];

            return response()->json([
                'items' => $preview->values(),
                'count' => $summary['variants_count'],
                'summary' => $summary,
                'has_errors' => $summary['errors_count'] > 0,
            ]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['scope' => $exception->getMessage()]);
        }
    }

    public function store(Request $request): RedirectResponse
    {
        $payload = $this->validatedPayload($request, requireChange: true);
        // A retry must resolve the original submission even if catalog prices changed meanwhile.
        if (! empty($payload['submission_token']) && PriceChangeDocument::query()->where('uuid', $payload['submission_token'])->exists()) {
            try {
                $document = $this->service->storeDraft($payload, collect());
                return redirect()->route('products.price-changes.show', $document)
                    ->with('success', 'این درخواست قبلاً ثبت شده است؛ همان سند نمایش داده می‌شود.');
            } catch (RuntimeException $exception) {
                return back()->withInput()->withErrors(['submission_token' => $exception->getMessage()]);
            }
        }
        $preview = $this->service->buildPreview($payload);

        if ($preview->isEmpty()) {
            return back()->withInput()->withErrors(['scope' => 'هیچ تنوعی برای این محدوده پیدا نشد.']);
        }
        if ($preview->doesntContain(fn ($item) => $item['status'] === PriceChangeDocumentItem::STATUS_VALID)) {
            return back()->withInput()->withErrors(['change_value' => 'هیچ آیتم معتبری برای ثبت وجود ندارد']);
        }

        try {
            $document = $this->service->storeDraft($payload, $preview);
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['submission_token' => $exception->getMessage()]);
        }

        return redirect()->route('products.price-changes.show', $document)->with('success', 'پیش‌نویس سند تغییر قیمت با موفقیت ثبت شد. قیمت کالاها هنوز تغییر نکرده است.');
    }

    public function show(PriceChangeDocument $document): View
    {
        $document->load(['items' => fn ($q) => $q->orderBy('id'), 'createdBy:id,name', 'appliedBy:id,name']);

        return view('products.price-changes.show', compact('document'));
    }

    public function apply(PriceChangeDocument $document): RedirectResponse
    {
        try {
            $document = $this->service->applyDocument($document, auth()->user());
            return redirect()->route('products.price-changes.show', $document)->with('success', 'سند اعمال شد و فقط قیمت فروش آینده تنوع‌ها تغییر کرد.');
        } catch (RuntimeException $exception) {
            return back()->withErrors(['apply' => $exception->getMessage()]);
        }
    }

    public function cancel(PriceChangeDocument $document): RedirectResponse
    {
        try {
            $document = $this->service->cancelDocument($document, auth()->user());
            return redirect()->route('products.price-changes.show', $document)->with('success', 'سند پیش‌نویس لغو شد و هیچ قیمتی تغییر نکرد.');
        } catch (RuntimeException $exception) {
            return back()->withErrors(['cancel' => $exception->getMessage()]);
        }
    }

    public function rootCategories(): JsonResponse
    {
        return response()->json(Category::query()->whereNull('parent_id')->orderBy('name')->get(['id', 'name', 'code']));
    }

    public function categoryChildren(Category $category): JsonResponse
    {
        $children = Category::query()->with('parent:id,name,parent_id')->whereIn('id', array_diff(Category::selfAndDescendantIds($category->id), [$category->id]))->orderBy('name')->get(['id', 'name', 'code', 'parent_id']);
        return response()->json($children->map(fn (Category $child) => ['id' => $child->id, 'text' => $this->service->categoryPath($child), 'parent_id' => $child->parent_id]));
    }

    public function productSearch(Request $request): JsonResponse
    {
        $payload = $this->validatedPayload($request, requireChange: false, partial: true);
        try {
            $this->service->assertScopeIsConsistent($payload);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['scope' => $exception->getMessage()]);
        }
        $term = Product::normalizeProductSearchTerm((string) ($payload['q'] ?? ''));
        $perPage = (int) ($payload['per_page'] ?? 20);
        $categoryId = (int) ($payload['subcategory_id'] ?? $payload['category_id'] ?? 0);
        $categoryIds = Category::selfAndDescendantIds($categoryId);
        $products = Product::query()
            ->with('category:id,name,parent_id')
            ->whereIn('products.category_id', $categoryIds)
            ->when($payload['include_active_products_only'] ?? true, fn ($q) => $q->where('is_sellable', true))
            ->when($payload['include_active_variants_only'] ?? true, fn ($q) => $q->whereHas('variants', fn ($variant) => $variant->where('is_active', true)))
            ->when($payload['in_stock_only'] ?? false, fn ($q) => $q->whereHas('variants', fn ($variant) => $variant->where('is_active', true)->where('stock', '>', 0)))
            ->when($term !== '', fn ($q) => $q->search($term))
            ->when($term === '', fn ($q) => $q->orderBy('products.name')->orderBy('products.id'))
            ->withCount([
                'variants as active_variants_count' => fn ($query) => $query->where('is_active', true),
                'variants as available_variants_count' => fn ($query) => $query->where('is_active', true)->where('stock', '>', 0),
            ])
            ->paginate($perPage, ['products.id', 'products.name', 'products.sku', 'products.code', 'products.category_id']);

        return response()->json([
            'results' => $products->getCollection()->map(fn (Product $product) => [
                'id' => $product->id,
                'text' => $product->name,
                'name' => $product->name,
                'code' => $product->code,
                'sku' => $product->sku,
                'category_path' => $product->category ? $this->service->categoryPath($product->category) : null,
                'active_variants_count' => (int) $product->active_variants_count,
                'available_variants_count' => (int) $product->available_variants_count,
            ])->values(),
            'pagination' => ['more' => $products->hasMorePages()],
            'meta' => ['current_page' => $products->currentPage(), 'total' => $products->total(), 'per_page' => $products->perPage()],
        ]);
    }

    public function productVariants(Product $product, Request $request): JsonResponse
    {
        $query = $product->variants()->orderBy('id');
        if ($request->boolean('include_active_variants_only', true)) $query->where('is_active', true);
        if ($request->boolean('in_stock_only')) $query->where('stock', '>', 0);
        return response()->json($query->get(['id', 'product_id', 'variant_name', 'variety_name', 'variant_code', 'sell_price', 'stock', 'is_active'])->map(fn (ProductVariant $variant) => [
            'id' => $variant->id, 'name' => $variant->variant_name ?: $variant->variety_name ?: 'تنوع اصلی', 'sku' => $variant->variant_code ?: $variant->sku,
            'sell_price' => (int) $variant->sell_price, 'stock' => (int) $variant->stock, 'is_active' => (bool) $variant->is_active,
        ]));
    }

    public function scopeSummary(Request $request): JsonResponse
    {
        try {
            $payload = $this->validatedPayload($request, requireChange: false);
            return response()->json($this->service->scopeCounts($payload));
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['scope' => $exception->getMessage()]);
        }
    }

    private function validatedPayload(Request $request, bool $requireChange = true, bool $partial = false): array
    {
        $changeTypes = array_keys(PriceChangeDocument::changeTypeLabels());
        $roundingModes = array_keys(PriceChangeDocument::roundingLabels());
        $rules = [
            'submission_token' => ['nullable', 'uuid'],
            'title' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:5000'],
            'category_id' => [$partial ? 'nullable' : 'required', 'integer', 'exists:categories,id'],
            'subcategory_id' => ['nullable', 'integer', 'exists:categories,id'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'variant_ids' => ['nullable', 'array'],
            'variant_ids.*' => ['integer', 'distinct', 'exists:product_variants,id'],
            'include_active_products_only' => ['sometimes', 'boolean'],
            'include_active_variants_only' => ['sometimes', 'boolean'],
            'in_stock_only' => ['sometimes', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:50'],
        ];
        if ($requireChange) {
            $rules += [
                'change_type' => ['required', Rule::in($changeTypes)],
                'change_value' => ['required', 'numeric', 'gt:0'],
                'rounding_mode' => ['required', Rule::in($roundingModes)],
            ];
        }
        $payload = $request->validate($rules);
        $payload['uniform_pricing'] = true;
        if (! empty($payload['variant_ids'])) {
            throw ValidationException::withMessages(['variant_ids' => 'قیمت در سطح محصول تنظیم می‌شود؛ انتخاب تنوع خاص مجاز نیست.']);
        }
        $payload['include_active_products_only'] = $request->boolean('include_active_products_only', true);
        $payload['include_active_variants_only'] = false;
        $payload['in_stock_only'] = false;
        $payload['variant_ids'] = array_values(array_unique(array_map('intval', $payload['variant_ids'] ?? [])));
        if (($payload['change_type'] ?? null) === PriceChangeDocument::CHANGE_DECREASE_PERCENT && (float) $payload['change_value'] >= 100) {
            throw ValidationException::withMessages(['change_value' => 'در کاهش درصدی مقدار باید کمتر از ۱۰۰ باشد.']);
        }
        return $payload;
    }
}
