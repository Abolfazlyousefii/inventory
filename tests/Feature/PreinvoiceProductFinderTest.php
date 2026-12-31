<?php

use App\Models\Category;
use App\Models\ModelList;
use App\Models\PreinvoiceDraftReservation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\SiteOrderStockHoldService;
use App\Services\WarehouseStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
    \Tests\Support\InventorySqliteTestSchema::forReservationProductLookup();
});

function signInForProductFinder(bool $allowed = true): User
{
    $user = User::factory()->create();
    if ($allowed) {
        $role = Role::findOrCreate('preinvoice-product-finder', 'web');
        $role->givePermissionTo(Permission::findOrCreate('preinvoices.create', 'web'));
        $pageId = DB::table('permissions')->where('key', 'page.sales.preinvoices')->value('id');
        DB::table('role_has_permissions')->insert(['role_id'=>$role->id,'permission_id'=>$pageId]);
        $user->assignRole($role);
    }
    test()->actingAs($user);

    return $user;
}

function finderProduct(Category $category, string $name, string $shortCode, array $variants): Product
{
    $product = Product::query()->create([
        'category_id' => $category->id, 'name' => $name, 'sku' => 'SKU-'.$shortCode,
        'code' => '03'.$shortCode, 'short_barcode' => $shortCode, 'barcode' => 'BAR-'.$shortCode,
        'stock' => collect($variants)->sum('stock'), 'reserved' => 0, 'price' => 1000, 'is_sellable' => true,
    ]);
    foreach ($variants as $index => $row) {
        ProductVariant::query()->create([
            'product_id' => $product->id, 'model_list_id' => $row['model_id'] ?? null,
            'variant_name' => $row['name'], 'variety_name' => $row['name'],
            'variant_code' => $row['code'] ?? ($shortCode.'-'.$index), 'variety_code' => str_pad((string) $index, 4, '0', STR_PAD_LEFT),
            'sell_price' => 1000, 'buy_price' => 500, 'stock' => $row['stock'], 'reserved' => 0,
            'is_active' => $row['active'] ?? true, 'sales_enabled' => $row['sales_enabled'] ?? true,
        ]);
    }

    return $product;
}

it('protects the finder with authentication and preinvoice create permission', function () {
    $this->getJson(route('preinvoice.api.product-finder', ['q' => 'A14']))->assertUnauthorized();
    signInForProductFinder(false);
    $this->getJson(route('preinvoice.api.product-finder', ['q' => 'A14']))->assertForbidden();
});

it('returns product-centric A14 model and variant matches with bounded previews and safe fields', function () {
    signInForProductFinder();
    $category = Category::query()->create(['name' => 'گارد']);
    $model = ModelList::query()->create(['model_name' => 'Galaxy A14', 'code' => 'A014']);
    $product = finderProduct($category, 'گارد اقیانوسی سامسونگ', '0054', [
        ['name' => 'Galaxy A14 4G', 'code' => 'V-A14-1', 'stock' => 31, 'model_id' => $model->id],
        ['name' => 'Galaxy A14 5G', 'code' => 'V-A14-2', 'stock' => 12, 'model_id' => $model->id],
        ['name' => 'Case A14 Blue', 'code' => 'V-A14-3', 'stock' => 5],
        ['name' => 'A14 Extra', 'code' => 'V-A14-4', 'stock' => 0],
    ]);

    $response = $this->getJson(route('preinvoice.api.product-finder', ['q' => 'a 14', 'in_stock_only' => 1]));
    $response->assertOk()->assertJsonPath('data.0.id', $product->id)
        ->assertJsonPath('data.0.matched_variants_count', 3)
        ->assertJsonCount(3, 'data.0.matched_variants')
        ->assertJsonPath('data.0.total_available_stock', 48);
    expect(array_keys($response->json('data.0')))->not->toContain('price', 'buy_price', 'margin', 'supplier');
});

it('searches product and variant codes and normalizes Persian digits and Arabic letters', function () {
    signInForProductFinder();
    $category = Category::query()->create(['name' => 'کیف']);
    $product = finderProduct($category, 'کیف یکتا', '1234', [['name' => 'مدل کوچک', 'code' => 'VAR-7788', 'stock' => 2]]);

    $this->getJson(route('preinvoice.api.product-finder', ['q' => '۱۲۳۴']))->assertJsonPath('data.0.id', $product->id);
    $this->getJson(route('preinvoice.api.product-finder', ['q' => 'VAR-7788']))->assertJsonPath('data.0.id', $product->id);
    $this->getJson(route('preinvoice.api.product-finder', ['q' => 'كيف يكتا']))->assertJsonPath('data.0.id', $product->id);
});

it('searches model brands and ranks exact models above product-name-only matches', function () {
    signInForProductFinder();
    $category = Category::query()->create(['name' => 'لوازم موبایل']);
    $model = ModelList::query()->create(['brand' => 'Samsung', 'model_name' => 'A14', 'code' => 'SM-A145']);
    $exactModel = finderProduct($category, 'محافظ نمایشگر ویژه', '3001', [
        ['name' => 'شفاف', 'stock' => 3, 'model_id' => $model->id],
    ]);
    $nameOnly = finderProduct($category, 'قاب A14 اقتصادی', '3002', [['name' => 'عمومی', 'stock' => 3]]);

    $a14 = $this->getJson(route('preinvoice.api.product-finder', ['q' => 'A14']))->assertOk();
    expect($a14->json('data.0.id'))->toBe($exactModel->id)
        ->and(collect($a14->json('data'))->pluck('id'))->toContain($nameOnly->id);

    $this->getJson(route('preinvoice.api.product-finder', ['q' => 'Samsung']))
        ->assertOk()->assertJsonPath('data.0.id', $exactModel->id);
});

it('applies stock flags and recursive category filters', function () {
    signInForProductFinder();
    $root = Category::query()->create(['name' => 'لوازم جانبی']);
    $child = Category::query()->create(['name' => 'گارد', 'parent_id' => $root->id]);
    $leaf = Category::query()->create(['name' => 'گارد سامسونگ', 'parent_id' => $child->id]);
    $available = finderProduct($leaf, 'محصول موجود', '1010', [['name' => 'A14', 'stock' => 4]]);
    $unavailable = finderProduct($leaf, 'محصول ناموجود', '2020', [['name' => 'A14', 'stock' => 9, 'sales_enabled' => false]]);

    $this->getJson(route('preinvoice.api.product-finder', ['category_id' => $root->id, 'in_stock_only' => 1]))
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $available->id);
    $ids = collect($this->getJson(route('preinvoice.api.product-finder', ['category_id' => $root->id, 'in_stock_only' => 0]))->json('data'))->pluck('id');
    expect($ids)->toContain($available->id, $unavailable->id);

    $this->getJson(route('preinvoice.api.product-finder', ['subcategory_id' => $child->id, 'in_stock_only' => 1]))
        ->assertJsonPath('data.0.id', $available->id);

    $details = $this->getJson('/preinvoice/api/products/'.$unavailable->id.'?include_unavailable=1')->assertOk();
    $details->assertJsonPath('data.product.varieties.0.sales_enabled', false)
        ->assertJsonPath('data.product.varieties.0.max_selectable_for_current_form', 0);
});

it('excludes inactive and sales-disabled variants from sellable totals', function () {
    signInForProductFinder();
    $category = Category::query()->create(['name' => 'موجودی']);
    $product = finderProduct($category, 'کالای ترکیبی', '4040', [
        ['name' => 'فعال', 'stock' => 7],
        ['name' => 'غیرفعال', 'stock' => 11, 'active' => false],
        ['name' => 'فروش بسته', 'stock' => 13, 'sales_enabled' => false],
    ]);

    $this->getJson(route('preinvoice.api.product-finder', ['q' => 'کالای ترکیبی']))
        ->assertOk()->assertJsonPath('data.0.id', $product->id)
        ->assertJsonPath('data.0.sellable_variants_count', 1)
        ->assertJsonPath('data.0.total_available_stock', 7);
});

it('validates oversized queries and paginates without duplicate products', function () {
    signInForProductFinder();
    $this->getJson(route('preinvoice.api.product-finder', ['q' => str_repeat('a', 101)]))->assertUnprocessable();
    $category = Category::query()->create(['name' => 'صفحه‌بندی']);
    foreach (range(1, 12) as $index) {
        finderProduct($category, 'کالای تست '.$index, str_pad((string) $index, 4, '0', STR_PAD_LEFT), [['name' => 'مدل تست', 'stock' => 1]]);
    }
    $first = $this->getJson(route('preinvoice.api.product-finder', ['q' => 'تست', 'per_page' => 10, 'page' => 1]))->assertOk();
    $second = $this->getJson(route('preinvoice.api.product-finder', ['q' => 'تست', 'per_page' => 10, 'page' => 2]))->assertOk();
    expect(collect($first->json('data'))->pluck('id')->intersect(collect($second->json('data'))->pluck('id')))->toBeEmpty();
});

it('keeps finder selection isolated from reservation and waits for modal hidden event', function () {
    $finder = file_get_contents(public_path('js/pages/preinvoice-product-finder.js'));
    $page = file_get_contents(resource_path('views/preinvoice/create.blade.php'));

    expect($finder)->toContain('AbortController')->toContain('hidden.bs.modal')
        ->toContain('setTimeout(() => search(1), 350)')
        ->toContain('preinvoice:product-selected')
        ->not->toContain('syncDraftReservation')->not->toContain('groupedSelections')->not->toContain('reservation')
        ->and($page)->toContain("document.addEventListener('preinvoice:product-selected'")
        ->toContain('id="openProductFinderBtn"')
        ->toContain('<span>یافتن کالا</span>')
        ->toContain('applyMotherProduct(product, true)')
        ->toContain('motherCodeInput')
        ->toContain('saveGroupSelectionBtn')
        ->toContain('await syncDraftReservation(groupedSelections)');
});

it('uses one bootstrap bundle and stable modal lifecycle without double submit', function () {
    $finder = file_get_contents(public_path('js/pages/preinvoice-product-finder.js'));
    $page = file_get_contents(resource_path('views/preinvoice/create.blade.php'));
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

    expect(substr_count($layout.$page, "lib/bootstrap.bundle.min.js"))->toBe(1)
        ->and($finder)->toContain('const finderModal = bootstrap.Modal.getOrCreateInstance(modalEl)')
        ->toContain('finderModal.hide()')
        ->and($page)->toContain("const groupPickerModal = bootstrap.Modal.getOrCreateInstance(groupPickerElement)")
        ->toContain('if (isSavingGroupSelection) return;')
        ->toContain('groupPickerModal.hide()')
        ->toContain("groupPickerElement.addEventListener('hidden.bs.modal'")
        ->toContain('cleanupOrphanedProductModalArtifacts')
        ->not->toContain("document.getElementById('groupPickerModal').style.display")
        ->not->toContain('new bootstrap.Modal');
});


it('requires stock on the matching model rather than another variant', function () {
    signInForProductFinder();
    $category = Category::query()->create(['name' => 'گارد']);
    $wrong = finderProduct($category, 'گارد A12 نامرتبط', '8101', [
        ['name' => 'A12', 'stock' => 0], ['name' => 'A13', 'stock' => 8],
    ]);
    $right = finderProduct($category, 'گارد موجود', '8102', [
        ['name' => 'A12', 'stock' => 3], ['name' => 'A12 آبی', 'stock' => 0],
        ['name' => 'A12 بسته', 'stock' => 5, 'sales_enabled' => false],
    ]);
    $this->getJson(route('preinvoice.api.product-finder', ['q' => 'A12']))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $right->id)
        ->assertJsonPath('data.0.picker_query', 'a12')->assertJsonCount(1, 'data.0.matched_variants');
    $this->getJson(route('preinvoice.api.product-finder', ['q' => 'گارد A12']))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $right->id)
        ->assertJsonPath('data.0.picker_query', 'a12');
    $ids = collect($this->getJson(route('preinvoice.api.product-finder', ['q' => 'A12', 'in_stock_only' => 0]))->json('data'))->pluck('id');
    expect($ids)->toContain($wrong->id, $right->id);
});


it('returns a read-only deduplicated model list of available sellable variants', function () {
    signInForProductFinder();
    $category = Category::create(['name' => 'گارد']);
    $model = ModelList::create(['model_name' => 'A12', 'brand' => 'Samsung', 'code' => 'SM-A12']);
    $product = finderProduct($category, 'گارد سولید', '8201', [
        ['name' => 'A12 مشکی', 'stock' => 4, 'model_id' => $model->id],
        ['name' => 'A12 آبی', 'stock' => 3, 'model_id' => $model->id],
        ['name' => 'A13', 'stock' => 0],
        ['name' => 'A14', 'stock' => 4, 'sales_enabled' => false],
    ]);
    $product->update(['models' => ['use_models' => true, 'use_designs' => true, 'model_list_ids' => [$model->id], 'design_count' => 3]]);
    $available = $product->variants()->where('stock', '>', 0)->where('sales_enabled', true)->orderBy('id')->get();
    $available[0]->update(['variety_name' => 'طرح مشکی']);
    $available[1]->update(['variety_name' => 'طرح کرم']);
    foreach ($available as $variant) \App\Models\WarehouseStock::create([
        'warehouse_id' => \App\Services\WarehouseStockService::centralWarehouseId(),
        'product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 2,
    ]);
    $before = DB::table('product_variants')->where('product_id', $product->id)->get()->toJson();
    $this->getJson(route('preinvoice.api.product-finder.models', $product))
        ->assertOk()->assertJsonCount(1, 'data.models')->assertJsonPath('data.models.0.name', 'A12')
        ->assertJsonPath('data.models.0.brand', 'Samsung')->assertJsonCount(0, 'data.colors')
        ->assertJsonMissingPath('data.price')->assertJsonMissingPath('data.stock')
        ->assertJsonPath('data.design_count', 2)->assertJsonCount(2, 'data.designs')
        ->assertJsonFragment(['designs' => ['طرح مشکی', 'طرح کرم']]);
    expect(DB::table('product_variants')->where('product_id', $product->id)->get()->toJson())->toBe($before);
    $product->update(['is_sellable' => false]);
    $this->getJson(route('preinvoice.api.product-finder.models', $product))->assertNotFound();
});

it('protects model lists with the existing finder permission', function () {
    $category = Category::create(['name' => 'کالا']);
    $product = finderProduct($category, 'نمونه', '8202', [['name'=>'مدل', 'stock'=>1]]);
    $this->getJson(route('preinvoice.api.product-finder.models', $product))->assertUnauthorized();
    signInForProductFinder(false);
    $this->getJson(route('preinvoice.api.product-finder.models', $product))->assertForbidden();
});


it('uses free central stock for model lists rather than reserved or stale projections', function () {
    signInForProductFinder();
    $category = Category::create(['name' => 'گارد']);
    $product = finderProduct($category, 'گارد آزمایش رزرو', '8301', [
        ['name' => 'رزروشده', 'stock' => 10],
        ['name' => 'آزاد مرکزی', 'stock' => 0],
        ['name' => 'فقط انبار دیگر', 'stock' => 8],
    ]);
    $variants = $product->variants()->orderBy('id')->get();
    $central = \App\Services\WarehouseStockService::centralWarehouseId();
    foreach ([0 => 0, 1 => 2] as $index => $quantity) \App\Models\WarehouseStock::create([
        'warehouse_id' => $central, 'product_id' => $product->id,
        'product_variant_id' => $variants[$index]->id, 'quantity' => $quantity,
    ]);
    $variants[0]->update(['reserved' => 10]);
    $other = \App\Models\Warehouse::create(['name' => 'انبار دیگر', 'type' => 'personnel']);
    \App\Models\WarehouseStock::create(['warehouse_id' => $other->id, 'product_id' => $product->id,
        'product_variant_id' => $variants[2]->id, 'quantity' => 8]);
    $this->getJson(route('preinvoice.api.product-finder.models', $product))->assertOk()
        ->assertJsonCount(1, 'data.models')->assertJsonPath('data.models.0.name', 'آزاد مرکزی');
});

it('blocks site-only bundles in all direct pickers and rejects new reservations without losing earlier holds', function () {
    signInForProductFinder();
    $category = Category::query()->create(['name' => 'Channel test']);
    $component = finderProduct($category, 'Cable', '8801', [['name' => 'Black', 'stock' => 6]]);
    $bundle = finderProduct($category, 'Cable Kit', '8802', [['name' => 'Kit', 'stock' => 0]]);
    $bundle->forceFill([
        'is_bundle' => true, 'bundle_stock_mode' => 'automatic', 'bundle_site_auto_publish' => true,
        'bundle_erp_sales_enabled' => true, 'bundle_site_publish_at' => now('UTC')->addDay()->toDateTimeString(),
    ])->saveQuietly();
    $key = ['bundle_variant_id' => $bundle->variants()->sole()->id, 'component_variant_id' => $component->variants()->sole()->id];
    DB::table('product_bundle_components')->insert($key + ['quantity' => 2]);
    DB::table('bundle_component_allocations')->insert($key + ['remaining' => 6]);

    $token = (string) \Illuminate\Support\Str::uuid();
    $sync = fn (int $quantity) => $this->postJson(route('preinvoice.api.reservations.sync'), [
        'reservation_token' => $token, 'submission_token' => $token,
        'items' => $quantity ? [['product_id' => $bundle->id, 'variant_id' => $key['bundle_variant_id'], 'quantity' => $quantity]] : [],
    ]);
    $finder = route('preinvoice.api.product-finder', ['q' => '8802', 'in_stock_only' => 0]);
    $this->getJson($finder)->assertOk()->assertJsonPath('data.0.id', $bundle->id);
    $sync(1)->assertOk();
    $this->assertDatabaseHas('bundle_component_allocations', $key + ['remaining' => 4]);

    $bundle->forceFill(['bundle_erp_sales_enabled' => false])->saveQuietly();
    $this->getJson($finder)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(route('preinvoice.api.products', ['q' => '8802']))->assertOk()->assertJsonCount(0, 'data.products.data');
    $this->getJson(route('preinvoice.api.product', [$bundle, 'include_unavailable' => 1]))->assertNotFound();
    $this->getJson(route('preinvoice.api.product-finder.models', $bundle))->assertNotFound();
    $sync(1)->assertOk();
    $sync(2)->assertUnprocessable();
    $this->assertDatabaseHas('bundle_component_allocations', $key + ['remaining' => 4]);
    $sync(0)->assertOk();
    $sync(1)->assertUnprocessable();
    $this->assertDatabaseHas('bundle_component_allocations', $key + ['remaining' => 6]);

    $bundle->forceFill(['bundle_site_auto_publish' => false, 'bundle_erp_sales_enabled' => true])->saveQuietly();
    $sync(1)->assertOk();
    $this->assertDatabaseHas('bundle_component_allocations', $key + ['remaining' => 4]);
    $this->getJson(route('preinvoice.api.product', $bundle))->assertOk()
        ->assertJsonPath('data.product.quantity', 2)
        ->assertJsonPath('data.product.varieties.0.free_stock', 2);
});

it('loads physical variant stock in a bounded number of reads without mixing showroom or held quantities', function () {
    config(['services.request_driven_site_stock' => false]);
    $seller = signInForProductFinder();
    $category = Category::create(['name' => 'Variant lookup']);
    $product = finderProduct($category, 'Many variants', '8501', array_map(fn ($n) => [
        'name' => sprintf('Model %03d', $n), 'stock' => 999, 'sales_enabled' => $n !== 3,
    ], range(1, 40)));
    $variants = $product->variants()->orderBy('id')->get();
    $central = WarehouseStockService::centralWarehouseId();
    $showroom = Warehouse::firstOrCreate(['type' => 'showroom', 'is_active' => true, 'parent_id' => null], ['name' => 'Showroom']);
    $stocks = [['warehouse_id' => $central, 'product_id' => $product->id, 'product_variant_id' => null, 'quantity' => 55]];
    foreach ($variants as $index => $variant) {
        if ($index !== 1) {
            $stocks[] = ['warehouse_id' => $central, 'product_id' => $product->id,
                'product_variant_id' => $variant->id, 'quantity' => $index + 10];
        }
    }
    $stocks[] = ['warehouse_id' => $showroom->id, 'product_id' => $product->id,
        'product_variant_id' => $variants[1]->id, 'quantity' => 6];
    DB::table('warehouse_stocks')->insert($stocks);
    $variants[0]->updateQuietly(['reserved' => 7]);
    $token = (string) \Illuminate\Support\Str::uuid();
    PreinvoiceDraftReservation::create([
        'token' => $token, 'user_id' => $seller->id, 'product_id' => $product->id,
        'variant_id' => $variants[0]->id, 'quantity' => 3, 'expires_at' => now()->addHour(),
        'reservation_scope' => 'temporary_online',
    ]);

    $url = route('preinvoice.api.product', [$product, 'include_unavailable' => 1, 'reservation_token' => $token]);
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $response = $this->getJson($url)->assertOk();
        $reads = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_starts_with($sql, 'select'));
    } finally {
        DB::disableQueryLog();
    }
    $response->assertJsonCount(40, 'data.product.varieties')
        ->assertJsonPath('data.product.varieties.0.free_stock', 10)
        ->assertJsonPath('data.product.varieties.0.current_token_reserved', 3)
        ->assertJsonPath('data.product.varieties.0.reserved_by_others', 4)
        ->assertJsonPath('data.product.varieties.0.max_selectable_for_current_form', 13)
        ->assertJsonPath('data.product.varieties.1.free_stock', 0)
        ->assertJsonPath('data.product.varieties.1.showroom_free_stock', 6)
        ->assertJsonPath('data.product.varieties.2.free_stock', 0)
        ->assertJsonPath('data.product.varieties.39.free_stock', 49);
    expect($reads->filter(fn ($sql) => str_contains($sql, 'from "warehouse_stocks"'))->count())->toBeLessThanOrEqual(3);
    expect($reads->count())->toBeLessThan(65);

    // Compare the entire response against the original per-variant service path.
    config(['services.request_driven_site_stock' => true]);
    $this->mock(SiteOrderStockHoldService::class)
        ->shouldReceive('expireUnpaid')->with(10)->atLeast()->once()->andReturn(0);
    $this->getJson($url)->assertOk()->assertExactJson($response->json());
    config(['services.request_driven_site_stock' => false]);

    DB::table('warehouse_stocks')->where('warehouse_id', $central)->where('product_variant_id', $variants[0]->id)
        ->update(['quantity' => 7]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.product.varieties.0.free_stock', 7);
});
