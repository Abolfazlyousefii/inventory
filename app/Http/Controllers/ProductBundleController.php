<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\WarehouseStock;
use App\Services\ProductBundleService;
use App\Services\WarehouseStockService;
use App\Support\BundleFormPayload;
use App\Support\BundlePublication;
use App\Support\PermissionCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Models\BundleAssembly;
use Illuminate\Support\Facades\DB;

/** Bundle management belongs to the existing Inventory products screen. */
class ProductBundleController extends Controller
{
    use Concerns\ManagesProductBundles;

    /** Search actual existing variants; no manually entered IDs or new catalog objects. */
    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required_without:category_id', 'nullable', 'string', 'min:2', 'max:100'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'exclude_variant_id' => ['nullable', 'integer', 'min:1'],
            'complete_products' => ['sometimes', 'boolean'],
            'stock_filter' => ['nullable', 'in:all,available'],
        ]);
        $term = \App\Support\PhoneNormalizer::normalizeDigits(trim($data['q'] ?? ''));
        $like = '%'.addcslashes($term, '%_\\').'%';
        $categories = isset($data['category_id']) ? \App\Models\Category::selfAndDescendantIds((int) $data['category_id']) : [];
        $eligible = ProductVariant::query()
            ->with('product:id,name,code,sku,is_bundle')
            ->where('is_active', true)->where('sales_enabled', true)
            ->whereHas('product', fn ($query) => $query->where('is_bundle', false)->where('is_sellable', true)
                ->when($categories, fn ($query) => $query->whereIn('category_id', $categories)))
            ->when($data['exclude_variant_id'] ?? null, fn ($query, $id) => $query->where('id', '!=', $id))
            ->when(($data['stock_filter'] ?? 'all') === 'available', fn ($query) => $query->whereIn('id', function ($query) {
                $query->select('product_variant_id')
                    ->from('warehouse_stocks')
                    ->where('warehouse_id', WarehouseStockService::centralWarehouseId())
                    ->groupBy('product_variant_id')
                    ->havingRaw('SUM(quantity) > 0');
            }));
        $matching = clone $eligible;
        if ($term !== '') {
            $matching->where(function ($query) use ($like) {
                $query->where('variant_name', 'like', $like)
                    ->orWhere('variant_code', 'like', $like)
                    ->orWhere('variety_name', 'like', $like)
                    ->orWhereHas('modelList', fn ($model) => $model->where('model_name', 'like', $like)
                        ->orWhere('brand', 'like', $like)->orWhere('code', 'like', $like))
                    ->orWhereHas('product', fn ($product) => $product->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('sku', 'like', $like)
                        ->orWhereHas('category', fn ($category) => $category->where('name', 'like', $like)));
            });
        }
        if ($request->boolean('complete_products')) {
            // Limit products, not variants: a product checkbox must represent its complete eligible group.
            $productIds = (clone $matching)->select('product_id')->distinct()
                ->orderBy('product_id')->limit(20)->pluck('product_id');
            $variants = $eligible->whereIn('product_id', $productIds)
                ->orderBy('product_id')->orderBy('id')->get();
        } else {
            $variants = $matching->orderBy('product_id')->orderBy('id')->limit(100)->get();
        }

        return response()->json(['results' => app(ProductBundleService::class)->componentRows($variants)]);
    }

    public function recipe(Request $request, Product $product, ProductBundleService $service): RedirectResponse
    {
        BundleFormPayload::merge($request, ['components']);
        $payload = $request->validate([
            'bundle_variant_id' => ['required', 'integer', 'exists:product_variants,id'],
            ...BundleFormPayload::componentRules(),
        ]);
        $this->ensureVariantBelongsToProduct($product, (int) $payload['bundle_variant_id']);
        // Recipe edits and saved prices are independent. The operator must explicitly
        // save the new server-calculated price before the bundle can be republished.
        $service->defineRecipe((int) $payload['bundle_variant_id'], $payload['components'],
            PermissionCatalog::userHasPermission($request->user(), 'inventory.adjust'));
        return $this->savedBundle($product->id, $product->bundle_stock_mode === 'automatic' ? 'دستور ساخت ذخیره شد؛ اکنون قیمت پیشنهادی جدید را در کارت قیمت ذخیره و سپس سهمیه/انتشار را بررسی کنید.' : 'ترکیب بسته ذخیره شد؛ اکنون می‌توانید بسته آماده مونتاژ کنید.');
    }

    public function assemble(Request $request, Product $product, ProductBundleService $service): RedirectResponse
    {
        $payload = $this->validateMovement($request);
        $this->ensureVariantBelongsToProduct($product, (int) $payload['bundle_variant_id']);
        $service->assemble((int) $payload['bundle_variant_id'], (int) $payload['quantity'],
            WarehouseStockService::centralWarehouseId(), (int) $request->user()->id);
        return $this->savedBundle($product->id, 'موجودی قطعات به بسته‌های آماده تبدیل شد.');
    }

    public function disassemble(Request $request, Product $product, ProductBundleService $service): RedirectResponse
    {
        $payload = $this->validateMovement($request);
        $this->ensureVariantBelongsToProduct($product, (int) $payload['bundle_variant_id']);
        $service->disassemble((int) $payload['bundle_variant_id'], (int) $payload['quantity'],
            WarehouseStockService::centralWarehouseId(), (int) $request->user()->id);
        return $this->savedBundle($product->id, 'بسته‌های آماده با ثبت سند به قطعات اصلی بازگردانده شدند.');
    }

    public function mode(Request $request, Product $product): RedirectResponse
    {
        $data = $request->validate([
            'bundle_stock_mode' => ['required', 'in:automatic,physical'],
            'confirm_physical_conversion' => ['nullable', 'accepted'],
        ]);
        if (!$product->is_bundle || $product->variants()->count() !== 1) {
            throw ValidationException::withMessages(['bundle_stock_mode' => 'ابتدا یک بسته با یک تنوع تعریف کنید.']);
        }
        $variantId = (int) $product->variants()->value('id');
        if ($product->bundle_stock_mode === $data['bundle_stock_mode']) return back();

        DB::transaction(function () use ($product, $variantId, $data, $request): void {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ($locked->bundle_stock_mode === $data['bundle_stock_mode']) return;
            // Converting an ERP-managed SKU changes whether its channel restrictions apply.
            if ($locked->bundle_site_auto_publish !== null) {
                abort_unless($request->user()?->hasPermission('products.change_status'), 403);
            }
            if (DB::table('invoice_items')->where('variant_id', $variantId)->exists()
                || DB::connection('site')->table('order_items')->where('price_id', $variantId)->exists()
                || BundleAssembly::query()->where('bundle_variant_id', $variantId)->exists()) {
                throw ValidationException::withMessages(['bundle_stock_mode' => 'برای تغییر نوع موجودی، سوابق فروش و مونتاژ این بسته ابتدا باید بررسی شود.']);
            }
            if (DB::connection('site')->table('products')->where('id', $locked->id)->where('published', 1)->exists()) {
                throw ValidationException::withMessages(['bundle_stock_mode' => 'ابتدا بسته را در سایت از حالت انتشار خارج کنید، سپس دوباره تلاش کنید.']);
            }

            $toPhysical = $locked->bundle_stock_mode === 'automatic' && $data['bundle_stock_mode'] === 'physical';
            if ($toPhysical) {
                if (!$request->boolean('confirm_physical_conversion')) {
                    throw ValidationException::withMessages(['bundle_stock_mode' => 'تأیید تطبیق بسته‌های آماده با قطعات اختصاص‌یافته الزامی است.']);
                }
                // A reservation made in automatic mode must be released in that same
                // mode. Never switch its stock source while orders/holds are active.
                if ((int) app(\App\Services\ReservationQueryService::class)
                    ->quantitiesByVariant(variantIds: [$variantId])->get($variantId, 0) > 0) {
                    throw ValidationException::withMessages(['bundle_stock_mode' => 'این بسته رزرو فعال دارد؛ ابتدا رزرو را تکمیل یا آزاد کنید.']);
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('site_stock_holds')
                    && DB::table('site_stock_holds')->whereIn('status', ['held', 'payment_confirmed'])
                        ->whereRaw('JSON_CONTAINS_PATH(bundle_allocated_lines, \'one\', ?) = 1', ['$.' . '"' . $variantId . '"'])
                        ->exists()) {
                    throw ValidationException::withMessages(['bundle_stock_mode' => 'این بسته سفارش سایت در جریان دارد؛ ابتدا آن را تعیین تکلیف کنید.']);
                }

                $recipe = DB::table('product_bundle_components')->where('bundle_variant_id', $variantId)
                    ->pluck('quantity', 'component_variant_id')->mapWithKeys(
                        fn ($quantity, $id) => [(int) $id => (int) $quantity]
                    )->all();
                if ($recipe === []) {
                    throw ValidationException::withMessages(['bundle_stock_mode' => 'دستور ساخت بسته تعریف نشده است.']);
                }
                $finished = (int) WarehouseStock::query()->where('product_variant_id', $variantId)
                    ->orderBy('id')->lockForUpdate()->get()->sum('quantity');
                if ($finished > 100000) {
                    throw ValidationException::withMessages(['bundle_stock_mode' => 'تعداد بسته‌های آماده از حد قابل تبدیل بیشتر است.']);
                }
                $allocations = DB::table('bundle_component_allocations')
                    ->where('bundle_variant_id', $variantId)
                    ->orderBy('component_variant_id')->lockForUpdate()
                    ->pluck('remaining', 'component_variant_id');
                $needed = $finished > 0 ? \App\Support\BundleRecipe::requirements($recipe, $finished) : [];
                // Finished stock may have been registered independently (no protected
                // components), or assembled from protected components. Do not mix the
                // two without reconciling them: partial protection is ambiguous.
                $hasAllocations = $allocations->contains(fn ($remaining) => (int) $remaining > 0);
                if ($hasAllocations) {
                    foreach ($needed as $partId => $quantity) {
                        if ($quantity > (int) ($allocations[$partId] ?? 0)) {
                            throw ValidationException::withMessages(['bundle_stock_mode' =>
                                'سهمیه قطعات برای پوشش بسته‌های آماده کافی نیست. ابتدا تعداد بسته‌ها و سهمیه قطعات را تطبیق دهید.']);
                        }
                    }
                    // Confirmed finished packages consume protected components; return
                    // only the unused component allocations to ordinary warehouse stock.
                    if ($finished > 0) {
                        app(\App\Services\BundleComponentAllocationService::class)
                            ->reserve([$variantId => $needed]);
                    }
                    app(\App\Services\BundleComponentAllocationService::class)
                        ->setAllocations($variantId, array_fill_keys(array_keys($recipe), 0));
                }
            } elseif (DB::table('bundle_component_allocations')->where('bundle_variant_id', $variantId)
                    ->where('remaining', '>', 0)->exists()
                || WarehouseStock::query()->where('product_variant_id', $variantId)->where('quantity', '>', 0)->exists()) {
                throw ValidationException::withMessages(['bundle_stock_mode' =>
                    'برای تبدیل به حالت خودکار، موجودی آماده و سهمیه قطعات باید صفر باشد.']);
            }
            $locked->update(['bundle_stock_mode' => $data['bundle_stock_mode']]);
            if ($toPhysical) {
                app(\App\Services\WeeklySalesQuotaPeriod::class)->captureVariants([$variantId], 'physical_bundle');
            }
        }, 3);
        return $this->savedBundle($product->id, 'روش موجودی بسته تغییر کرد؛ موجودی واقعی بسته در فاکتور قابل استفاده است.');
    }

    /** Publication for automatic bundles is controlled in Inventory, not Site Admin. */
    public function sitePublication(Request $request, Product $product): RedirectResponse
    {
        DB::transaction(function () use ($request, $product): void {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if (!$locked->is_bundle || $locked->bundle_stock_mode !== 'automatic'
                || $locked->variants()->count() !== 1 || $locked->bundle_archived_at !== null) {
                throw ValidationException::withMessages(['bundle_channel' => 'مدیریت انتشار فقط برای بسته خودکار خارج از بایگانی مجاز است.']);
            }
            $attributes = BundlePublication::attributes($request, $locked);
            if ($attributes['bundle_site_auto_publish'] && $locked->is_sellable) {
                // A zero quota is allowed, but a stale saved price or invalid recipe is not.
                $variant = $locked->variants()->lockForUpdate()->sole();
                $issues = app(ProductBundleService::class)->resumeReadinessIssues($locked, $variant, requireCapacity: false);
                if ($issues) {
                    throw ValidationException::withMessages(['bundle_channel' => $issues[0]['message']]);
                }
            }
            $before = $locked->only(array_keys($attributes));
            $locked->forceFill($attributes);
            if ($locked->isDirty()) {
                $locked->save();
                $this->auditManagementAction($locked, (int) $request->user()->id, 'channels', 'ویرایش کانال فروش و زمان انتشار بسته', $before);
            }
        }, 3);
        return $this->savedBundle($product->id, 'کانال فروش و زمان انتشار ذخیره و با سایت همگام شد.');
    }

    /** Save bundle discount from Inventory only. Website price is a synced read-only projection. */
    public function pricing(Request $request, Product $product): RedirectResponse
    {
        BundleFormPayload::merge($request);
        $data = $request->validate([
            'bundle_discount_type' => ['required', 'in:percent,final'],
            'bundle_discount_value' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ]);
        if (!$product->is_bundle || $product->bundle_stock_mode !== 'automatic' || $product->variants()->count() !== 1
            || ($product->bundle_quantity_mode ?? 'shared') !== 'shared') {
            throw ValidationException::withMessages(['bundle_discount_value' => 'این تنظیم فقط برای بسته خودکار با موجودی یکسان مجاز است.']);
        }
        DB::transaction(function () use ($product, $data) {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $variant = ProductVariant::query()->where('product_id', $product->id)->lockForUpdate()->firstOrFail();
            $quote = app(\App\Services\BundleDiscountService::class)->quoteForBundle(
                (int) $variant->id, $data['bundle_discount_type'], (int) $data['bundle_discount_value']
            );
            $locked->forceFill([
                'bundle_discount_type' => $data['bundle_discount_type'],
                'bundle_discount_value' => (int) $data['bundle_discount_value'],
                'price' => $quote['final'],
                'uniform_sale_price' => $quote['final'],
            ])->save();
            $variant->forceFill(['sell_price' => $quote['final']])->save();
        }, 3);
        return $this->savedBundle($product->id, 'تخفیف بسته ذخیره و با سایت همگام شد.');
    }

    /** Allocate real, protected stock to the bundle. Not a virtual sales cap. */
    public function policy(Request $request, Product $product): RedirectResponse
    {
        BundleFormPayload::merge($request, ['allocations', 'expected_allocations']);
        $data = $request->validate([
            'bundle_quantity_mode' => ['required', 'in:shared'],
            'bundle_shared_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'allocations' => ['nullable', 'array'],
            'allocations.*' => ['required', 'integer', 'min:0', 'max:1000000'],
            'expected_allocations' => ['required', 'array'],
            'expected_allocations.*' => ['required', 'integer', 'min:0', 'max:1000000'],
            'reason' => ['nullable', 'string', 'min:10', 'max:500'],
        ]);
        if (!$product->is_bundle || $product->bundle_stock_mode !== 'automatic' || $product->variants()->count() !== 1) {
            throw ValidationException::withMessages(['bundle_quantity_mode' => 'این گزینه فقط برای بسته خودکار است.']);
        }
        $bundleVariantId = (int) $product->variants()->value('id');
        $shared = $data['bundle_quantity_mode'] === 'shared';
        if ($shared && !isset($data['bundle_shared_quantity'])) {
            throw ValidationException::withMessages(['bundle_shared_quantity' => 'یک مقدار برای سهم هر قطعه وارد کنید.']);
        }
        DB::transaction(function () use ($product, $bundleVariantId, $shared, $data, $request) {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ($locked->bundle_stock_mode !== 'automatic') {
                throw ValidationException::withMessages(['bundle_quantity_mode' => 'روش موجودی تغییر کرده است؛ صفحه را بازخوانی کنید.']);
            }
            $switching = ($locked->bundle_quantity_mode ?? 'custom') !== $data['bundle_quantity_mode'];
            if ($switching && (DB::table('invoice_items')->where('variant_id', $bundleVariantId)->exists()
                || DB::connection('site')->table('order_items')->where('price_id', $bundleVariantId)->exists()
                || DB::connection('site')->table('products')->where('id', $product->id)->where('published', 1)->exists())) {
                throw ValidationException::withMessages(['bundle_quantity_mode' => 'برای تغییر روش اختصاص قطعه ابتدا بسته را از انتشار خارج کنید؛ سابقه فروش نیز باید بررسی شود.']);
            }
            $recipe = DB::table('product_bundle_components')->where('bundle_variant_id', $bundleVariantId)
                ->pluck('quantity', 'component_variant_id');
            if ($recipe->isEmpty()) {
                throw ValidationException::withMessages(['allocations' => 'ابتدا قطعات بسته را تعیین کنید.']);
            }
            $current = DB::table('bundle_component_allocations')
                ->where('bundle_variant_id', $bundleVariantId)->pluck('remaining', 'component_variant_id');
            foreach ($recipe as $variantId => $perBundle) {
                $expected = $data['expected_allocations'][$variantId] ?? null;
                if ($expected === null || (int) $expected !== (int) ($current[$variantId] ?? 0)) {
                    throw ValidationException::withMessages(['allocations' => 'موجودی این بسته تغییر کرده است. صفحه را تازه کنید و دوباره ثبت کنید.']);
                }
            }
            $desired = [];
            foreach ($recipe as $variantId => $perBundle) {
                if ($shared) {
                    $desired[(int) $variantId] = (int) $data['bundle_shared_quantity'] * (int) $perBundle;
                    if ($desired[(int) $variantId] > 1000000) {
                        throw ValidationException::withMessages(['bundle_shared_quantity' => 'سهم این تنوع بیشتر از حد مجاز است؛ تعداد بسته یا تعداد قطعه را کاهش دهید.']);
                    }
                } else {
                    if (!array_key_exists((string) $variantId, $data['allocations'] ?? [])
                        && !array_key_exists((int) $variantId, $data['allocations'] ?? [])) {
                        throw ValidationException::withMessages(['allocations' => 'برای تمام قطعات، موجودی اختصاصی تعیین کنید.']);
                    }
                    $desired[(int) $variantId] = (int) ($data['allocations'][$variantId]);
                }
            }
            if (collect($desired)->contains(fn ($qty, $id) => (int) $qty !== (int) ($current[$id] ?? 0))
                && !PermissionCatalog::userHasPermission($request->user(), 'inventory.adjust')) {
                throw ValidationException::withMessages(['allocations' => 'برای تغییر سهم موجودی انبار، دسترسی اصلاح موجودی لازم است.']);
            }
            $changed = [];
            foreach ($desired as $id => $next) {
                $before = (int) ($current[$id] ?? 0);
                if ($next !== $before) {
                    $changed[] = ['variant_id' => $id, 'before' => $before, 'after' => $next,
                        'ordinary_stock_delta' => $before - $next];
                }
            }
            if ($changed) {
                // This same guard also covers legacy holds identified by hold_lines.
                try {
                    app(\App\Services\UnusedBundleAllocationReleaseService::class)->assertSafeToRelease($bundleVariantId);
                } catch (\InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['allocations' => 'سفارش/رزرو فعال یا بسته فیزیکی تطبیق‌نیافته وجود دارد؛ ابتدا آن را تعیین تکلیف کنید.']);
                }
                app(\App\Services\BundleComponentAllocationService::class)->setAllocations($bundleVariantId, $desired);
                DB::table('bundle_management_events')->insert([
                    'event_id' => (string) \Illuminate\Support\Str::uuid(),
                    'bundle_variant_id' => $bundleVariantId, 'actor_id' => (int) $request->user()->id,
                    'action' => 'allocation_adjust',
                    'reason' => (trim($data['reason'] ?? '') ?: 'تغییر تعداد بسته در پنل مدیریت موجودی'),
                    'details' => json_encode(['warehouse_id' => WarehouseStockService::centralWarehouseId(),
                        'rows' => $changed], JSON_THROW_ON_ERROR), 'created_at' => now(),
                ]);
            }
            $locked->update(['bundle_quantity_mode' => $data['bundle_quantity_mode'], 'bundle_shared_remaining' => null]);
        }, 3);
        return $this->savedBundle($product->id, 'سهمیه بسته ذخیره شد. قطعات آزادشده به موجودی عادی همان تنوع بازگشتند و قطعات افزوده‌شده از موجودی عادی کسر شدند. موجودی سایت همگام شد.');
    }

    /** Preview only; never changes stock or triggers a Site update. */
    public function releasePreview(Request $request, Product $product, \App\Services\UnusedBundleAllocationReleaseService $service): JsonResponse
    {
        $data = $request->validate(['keep' => ['required', 'integer', 'min:0', 'max:1000000']]);
        $this->assertManagementAccess($request, $product, 'inventory.adjust');
        try {
            $plan = $service->preview((int) $product->variants()->sole()->id, (int) $data['keep']);
            if ($plan['released_total'] > 0) $service->assertSafeToRelease((int) $product->variants()->sole()->id);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['keep' => $exception->getMessage()]);
        }
        $ids = array_column($plan['rows'], 0);
        $names = ProductVariant::query()->with('product')->whereIn('id', $ids)->get()->mapWithKeys(fn ($part) => [
            (int) $part->id => ($part->product?->name ?? '') .' — '.($part->variant_name ?: $part->variety_name ?: $part->variant_code),
        ]);
        $plan['rows'] = array_map(fn ($row) => ['id' => $row[0], 'name' => (string) ($names[$row[0]] ?? $row[0]),
            'per_bundle' => $row[1], 'stock' => $row[2], 'remaining' => $row[3],
            'keep' => $row[4], 'release' => $row[5]], $plan['rows']);
        unset($plan['desired']);
        return response()->json($plan);
    }

    public function release(Request $request, Product $product, \App\Services\UnusedBundleAllocationReleaseService $service): RedirectResponse
    {
        $data = $request->validate([
            'keep' => ['required', 'integer', 'min:0', 'max:1000000'],
            'preview_token' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);
        $this->assertManagementAccess($request, $product, 'inventory.adjust');
        try {
            $plan = $service->apply((int) $product->variants()->sole()->id, (int) $data['keep'],
                $data['preview_token'], (int) $request->user()->id, $data['reason']);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['keep' => $exception->getMessage()]);
        }
        if ($plan['released_total'] <= 0) return back()->with('success', 'سهمیه تغییری نکرد.');
        return $this->savedBundle($product->id, 'آزادسازی ثبت شد: '.number_format($plan['released_total']).' قطعه. شناسه رویداد: '.($plan['event_id'] ?? 'بدون تغییر'));
    }

    /** Pausing is not cancellation: existing orders, holds and stock are preserved. */
    public function sale(Request $request, Product $product): RedirectResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:10', 'max:500']]);
        $this->assertManagementAccess($request, $product, 'products.change_status', false);
        $enable = (bool) $data['enabled'];
        DB::transaction(function () use ($product, $request, $data, $enable): void {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ($enable) {
                if ($locked->bundle_archived_at !== null) throw ValidationException::withMessages(['enabled' => 'ابتدا سبد را از بایگانی برگردانید.']);
                $variant = $locked->variants()->sole();
                $issues = app(ProductBundleService::class)->resumeReadinessIssues($locked, $variant);
                if ($issues) {
                    throw ValidationException::withMessages(['enabled' => $issues[0]['message']]);
                }
            }
            $locked->forceFill(['is_sellable' => $enable])->save();
            if ($enable && $locked->wasChanged('is_sellable') && $locked->bundle_stock_mode !== 'automatic') {
                app(\App\Services\WeeklySalesQuotaPeriod::class)->captureVariants([(int) $variant->id], 'sales_enabled');
            }
            $this->auditManagementAction($locked, (int) $request->user()->id, $enable ? 'resume' : 'pause', $data['reason']);
        }, 3);
        return $this->savedBundle($product->id, $enable ? 'فروش سبد فعال شد.' : 'فروش سبد متوقف شد؛ رزروهای قبلی محفوظ هستند.');
    }

    /** Archive is a reversible catalog state, not a delete or inventory transfer. */
    public function archive(Request $request, Product $product, \App\Services\UnusedBundleAllocationReleaseService $service): RedirectResponse
    {
        $data = $request->validate(['restore' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:10', 'max:500']]);
        $this->assertManagementAccess($request, $product, 'products.edit', false);
        $restore = (bool) $data['restore'];
        try {
            DB::transaction(function () use ($product, $service, $request, $data, $restore): void {
                $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $variant = $locked->variants()->sole();
                if (!$restore) {
                    if ($locked->is_sellable) {
                        throw ValidationException::withMessages(['restore' => 'برای بایگانی ابتدا فروش و انتشار را متوقف کنید.']);
                    }
                    $service->assertSafeToRelease((int) $variant->id);
                    if (DB::table('bundle_component_allocations')->where('bundle_variant_id', $variant->id)->where('remaining', '>', 0)->exists()) {
                        throw ValidationException::withMessages(['restore' => 'ابتدا سهمیه آزاد قطعات را تعیین تکلیف کنید.']);
                    }
                }
                $locked->forceFill(['bundle_archived_at' => $restore ? null : now(), 'is_sellable' => false])->save();
                $this->auditManagementAction($locked, (int) $request->user()->id, $restore ? 'restore' : 'archive', $data['reason']);
            }, 3);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['restore' => $exception->getMessage()]);
        }
        return $this->savedBundle($product->id, $restore ? 'سبد بازگردانده شد؛ فروش همچنان متوقف است.' : 'سبد بایگانی شد؛ هیچ موجودی یا سابقه‌ای حذف نشد.');
    }

    private function assertManagementAccess(Request $request, Product $product, string $permission, bool $automaticOnly = true): void
    {
        if (!$product->is_bundle || ($automaticOnly && $product->bundle_stock_mode !== 'automatic') || $product->variants()->count() !== 1) abort(404);
        abort_unless(PermissionCatalog::userHasPermission($request->user(), $permission), 403);
    }

    private function validateMovement(Request $request): array
    {
        return $request->validate([
            'bundle_variant_id' => ['required', 'integer', 'exists:product_variants,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);
    }

    private function ensureVariantBelongsToProduct(Product $product, int $variantId): void
    {
        if (!$product->variants()->whereKey($variantId)->exists()) {
            throw ValidationException::withMessages(['bundle_variant_id' => 'تنوع بسته متعلق به این کالا نیست.']);
        }
    }
}
