<?php
namespace Tests\Feature;

use App\Models\{Category, Product, ProductVariant, User, WarehouseStock};
use App\Services\{WarehouseStockService, AutomaticBundleAvailabilityService, BundleDiscountService};
use App\Services\Sync\SyncProductsToSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Database\Schema\Blueprint;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LargeProductBundleTest extends TestCase
{
    use RefreshDatabase;

    public function test_json_payload_preserves_more_than_the_old_component_limit(): void
    {
        $rows=array_map(fn($id)=>['variant_id'=>$id,'quantity'=>1],range(1,6001));
        $request=\Illuminate\Http\Request::create('/','POST',['bundle_form_payload'=>json_encode(['components'=>$rows])]);
        \App\Support\BundleFormPayload::merge($request,['components']);
        $this->assertSame($rows,$request->input('components'));
        $this->assertCount(6001,\App\Support\BundleRecipe::normalize(99999,$request->input('components')));
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Bundle tables are provisioned separately in production, outside the recovered baseline.
        $bundleColumns = [
            'is_bundle' => fn (Blueprint $t) => $t->boolean('is_bundle')->default(false),
            'bundle_stock_mode' => fn (Blueprint $t) => $t->string('bundle_stock_mode')->default('physical'),
            'bundle_discount_type' => fn (Blueprint $t) => $t->string('bundle_discount_type')->nullable(),
            'bundle_discount_value' => fn (Blueprint $t) => $t->bigInteger('bundle_discount_value')->nullable(),
        ];
        foreach ($bundleColumns as $column => $addColumn) {
            if (! Schema::hasColumn('products', $column)) {
                Schema::table('products', $addColumn);
            }
        }
        Schema::create('product_bundle_components', function(Blueprint $t) {
            $t->id(); $t->integer('bundle_variant_id'); $t->integer('component_variant_id'); $t->integer('quantity');
            $t->string('discount_type')->default('percent'); $t->bigInteger('discount_value')->default(0); $t->timestamps();
            $t->unique(['bundle_variant_id','component_variant_id']);
        });
        Schema::create('bundle_component_allocations', function(Blueprint $t) {
            $t->id(); $t->integer('bundle_variant_id'); $t->integer('component_variant_id'); $t->integer('remaining'); $t->timestamps();
            $t->unique(['bundle_variant_id','component_variant_id']);
        });
        (require database_path('migrations/2026_10_24_210000_complete_legacy_bundle_settings.php'))->up();

    }

    private function catalog(int $count = 300): array
    {
        config(['database.connections.site' => ['driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>false]]);
        DB::purge('site');
        Schema::connection('site')->create('products', function(Blueprint $t){$t->id();$t->boolean('published')->default(false);});
        Schema::connection('site')->create('order_items', function(Blueprint $t){$t->id();$t->integer('price_id');});
        DB::connection()->getPdo()->sqliteCreateFunction('JSON_CONTAINS_PATH', fn()=>0, -1);
        $user=User::factory()->create(['is_active'=>true,'can_access_erp'=>true]);
        $user->assignRole(Role::findOrCreate('Owner','web'));
        $this->actingAs($user);
        $category=Category::create(['name'=>'Bundle test','code'=>'77']);
        $product=Product::withoutEvents(fn()=>Product::create(['name'=>'Large component product','category_id'=>$category->id,'code'=>'770001','sku'=>'LARGE-TEST','is_sellable'=>true,'is_bundle'=>false,'price'=>1000]));
        $central=WarehouseStockService::centralWarehouseId();
        $rows=[];
        for($n=1;$n<=$count;$n++){
            $variant=ProductVariant::withoutEvents(fn()=>ProductVariant::create(['product_id'=>$product->id,'variant_name'=>'Variant '.$n,'variant_code'=>'LARGE-'.$n,'variety_code'=>str_pad((string)$n,4,'0',STR_PAD_LEFT),'sell_price'=>1000,'is_active'=>true,'sales_enabled'=>true,'stock'=>10]));
            WarehouseStock::withoutEvents(fn()=>WarehouseStock::create(['warehouse_id'=>$central,'product_id'=>$product->id,'product_variant_id'=>$variant->id,'quantity'=>10]));
            $rows[]=['variant_id'=>$variant->id,'quantity'=>1,'discount_type'=>'percent','discount_value'=>0];
        }
        return [$category,$product,$central,$rows];
    }

    public function test_complete_product_search_returns_all_300_eligible_variants(): void
    {
        [, $product,, $rows]=$this->catalog();
        $response=$this->getJson(route('products.bundle.search',['q'=>$product->name,'complete_products'=>1]))->assertOk()->assertJsonCount(300,'results');
        $this->assertSame(array_column($rows,'variant_id'),array_column($response->json('results'),'id'));
        $this->getJson(route('products.bundle.search',['q'=>$product->name]))->assertOk()->assertJsonCount(100,'results');
        if ($file = getenv('BUNDLE_BROWSER_FIXTURE')) file_put_contents($file, $this->get(route('products.create'))->assertOk()->getContent());
    }

    public function test_300_component_bundle_creation_allocation_edit_and_site_snapshot_preserve_all_items(): void
    {
        [$category,$source,$central,$rows]=$this->catalog();
        $this->mock(SyncProductsToSite::class)->shouldReceive('syncProduct')->andReturn([]);
        $this->post(route('products.store'),[
            'product_type'=>'bundle','bundle_stock_mode'=>'automatic','bundle_quantity_mode'=>'shared',
            'bundle_discount_type'=>'percent','bundle_discount_value'=>0,'bundle_shared_quantity'=>2,
            'category_id'=>$category->id,'name'=>'Large 300 bundle','is_sellable'=>1,'sell_price'=>300000,
            'bundle_form_payload'=>json_encode(['components'=>$rows],JSON_THROW_ON_ERROR),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $bundle=Product::where('name','Large 300 bundle')->firstOrFail();
        $this->assertFalse($bundle->bundle_site_auto_publish);
        $this->assertTrue($bundle->bundle_erp_sales_enabled);
        $this->assertNull($bundle->bundle_site_publish_at);
        $variantId=(int)$bundle->variants()->value('id');
        $this->assertSame(300,DB::table('product_bundle_components')->where('bundle_variant_id',$variantId)->count());
        $this->assertSame(300,DB::table('bundle_component_allocations')->where('bundle_variant_id',$variantId)->where('remaining',2)->count());
        $this->assertSame(300,DB::table('warehouse_stocks')->where('product_id',$source->id)->where('warehouse_id',$central)->where('quantity',8)->count());
        $this->assertSame(2,app(AutomaticBundleAvailabilityService::class)->available($variantId));
        $this->assertSame(300000,app(BundleDiscountService::class)->quoteForBundle($variantId,'percent',0)['final']);
        $sync=new SyncProductsToSite;
        $snapshot=(new \ReflectionMethod($sync,'bundleContentsFor'))->invoke($sync,$bundle);
        $this->assertCount(300,$snapshot);
        $this->assertSame(300,array_sum(array_column($snapshot,'quantity')));
        $expected=array_fill_keys(array_column($rows,'variant_id'),2);
        $this->post(route('products.bundle.policy',$bundle),[
            'bundle_quantity_mode'=>'shared','bundle_shared_quantity'=>0,
            'bundle_form_payload'=>json_encode(['expected_allocations'=>$expected],JSON_THROW_ON_ERROR),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(300,DB::table('warehouse_stocks')->where('product_id',$source->id)->where('warehouse_id',$central)->where('quantity',10)->count());
        $this->post(route('products.bundle.recipe',$bundle),[
            'bundle_variant_id'=>$variantId,'bundle_form_payload'=>json_encode(['components'=>$rows],JSON_THROW_ON_ERROR),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(300,DB::table('product_bundle_components')->where('bundle_variant_id',$variantId)->count());
    }

    public function test_category_model_and_free_stock_filters_share_the_same_eligible_variants(): void
    {
        [$category, , , $rows] = $this->catalog(2);
        $id = $rows[0]['variant_id'];
        $model = \App\Models\ModelList::create(['model_name' => 'Model Z91', 'brand' => 'Test', 'code' => '919']);
        DB::table('product_variants')->where('id', $id)->update(['model_list_id' => $model->id]);
        DB::table('warehouse_stocks')->where('product_variant_id', $rows[1]['variant_id'])->update(['quantity' => 0]);

        $this->getJson(route('products.bundle.search', ['q' => 'Z۹۱']))->assertOk()
            ->assertJsonCount(1, 'results')->assertJsonPath('results.0.id', $id);
        $this->getJson(route('products.bundle.search', [
            'category_id' => $category->id, 'stock_filter' => 'available', 'complete_products' => 1,
        ]))->assertOk()->assertJsonCount(1, 'results')->assertJsonPath('results.0.stock', 10);
    }

    public function test_bundle_form_protects_price_quota_schedule_and_channel_through_pause_and_resume(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 20:59', 'Asia/Tehran'));
        [$category, , , $rows] = $this->catalog(2);
        $rows[0]['quantity'] = '۲';
        $rows[0]['discount_type'] = 'fixed';
        $rows[0]['discount_value'] = '١٠٠';
        $this->mock(SyncProductsToSite::class)->shouldReceive('syncProduct')->andReturn([]);
        $payload = [
            'product_type' => 'bundle', 'category_id' => $category->id, 'name' => 'Scheduled bundle',
            'bundle_shared_quantity' => '٣', 'bundle_discount_type' => 'percent', 'bundle_discount_value' => '۱۰',
            'sell_price' => 1, 'buy_price' => 999, 'bundle_channel' => 'site',
            'bundle_publish_mode' => 'scheduled', 'bundle_publish_date' => '۱۴۰۵/۰۹/۲۹', 'bundle_publish_time' => '۲۱:۰۰',
            'bundle_form_payload' => json_encode(['components' => $rows], JSON_THROW_ON_ERROR),
        ];
        $this->post(route('products.store'), $payload)->assertSessionHasNoErrors()->assertSessionHas('success');
        $product = Product::where('name', 'Scheduled bundle')->firstOrFail();
        $variant = $product->variants()->sole();
        $this->assertSame(2520, $variant->sell_price);
        $this->assertNull($variant->buy_price);
        $this->assertSame('2026-12-20 17:30:00', $product->bundle_site_publish_at);
        $this->assertFalse($product->allowsSiteSales());
        $this->assertFalse($product->allowsErpSales());
        $this->assertDatabaseHas('bundle_management_events', ['action' => 'channels', 'actor_id' => auth()->id(),
            'bundle_variant_id' => $variant->id]);

        $this->post(route('products.bundle.sale', $product), [
            'enabled' => 0, 'reason' => 'Pause for maintenance',
        ])->assertSessionHasNoErrors();
        $this->travel(1)->minute();
        $this->assertFalse($product->fresh()->allowsSiteSales());
        $this->post(route('products.bundle.sale', $product), [
            'enabled' => 1, 'reason' => 'Resume after maintenance',
        ])->assertSessionHasNoErrors();
        $this->assertTrue($product->fresh()->allowsSiteSales());
        $this->assertFalse($product->fresh()->allowsErpSales());
        $this->assertSame($product->bundle_site_publish_at, $product->fresh()->bundle_site_publish_at);

        $this->mock(SyncProductsToSite::class)->shouldReceive('syncProduct')->andThrow(new \RuntimeException('Site offline'));
        $this->post(route('products.bundle.site-publication', $product), ['bundle_channel' => 'erp'])
            ->assertSessionHas('error')->assertSessionMissing('success');
        $this->assertTrue($product->fresh()->allowsErpSales());
        $this->assertFalse($product->fresh()->allowsSiteSales());
        $this->assertDatabaseHas('bundle_component_allocations', ['bundle_variant_id' => $variant->id,
            'component_variant_id' => $rows[0]['variant_id'], 'remaining' => 6]);
        $this->assertDatabaseHas('bundle_component_allocations', ['bundle_variant_id' => $variant->id,
            'component_variant_id' => $rows[1]['variant_id'], 'remaining' => 3]);
    }

    public function test_paused_creation_preserves_discounts_and_requires_permission_to_switch_channels_or_free_stock(): void
    {
        [$category, , , $rows] = $this->catalog(1);
        $owner = auth()->user();
        $this->mock(SyncProductsToSite::class)->shouldReceive('syncProduct')->andReturn([]);
        $payload = [
            'product_type' => 'bundle', 'category_id' => $category->id, 'name' => 'Paused bundle',
            'is_sellable' => 0, 'bundle_channel' => 'both', 'bundle_publish_mode' => 'immediate',
            'bundle_shared_quantity' => 2, 'bundle_discount_type' => 'final', 'bundle_discount_value' => 900,
        ];
        $row = ['variant_id' => $rows[0]['variant_id'], 'quantity' => 2, 'discount_type' => 'fixed', 'discount_value' => 100];
        $this->postJson(route('products.store'), $payload + ['components' => [$row, $row]])
            ->assertUnprocessable()->assertJsonValidationErrors('components.0.variant_id');
        $this->assertDatabaseMissing('products', ['name' => 'Paused bundle']);
        $this->post(route('products.store'), $payload + ['components' => [$row]])->assertSessionHasNoErrors();
        $product = Product::where('name', 'Paused bundle')->firstOrFail();
        $variant = $product->variants()->sole();
        $this->assertFalse($product->is_sellable);
        $this->assertTrue($product->bundle_site_auto_publish);
        $this->assertSame(900, $variant->sell_price);
        DB::table('product_variants')->where('id', $variant->id)->update(['buy_price' => 720]);

        $reader = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $reader->permissions()->attach(DB::table('permissions')->where('key', 'page.products')->value('id'));
        $this->actingAs($reader)->post(route('products.bundle.site-publication', $product), [
            'bundle_channel' => 'erp',
        ])->assertForbidden();
        $this->post(route('products.bundle.mode', $product), [
            'bundle_stock_mode' => 'physical', 'confirm_physical_conversion' => 1,
        ])->assertForbidden();
        $this->assertTrue($product->fresh()->bundle_site_auto_publish);
        $edit = ['bundle_variant_id' => $variant->id, 'components' => [['variant_id' => $row['variant_id'], 'quantity' => '۱']]];
        $this->post(route('products.bundle.recipe', $product), $edit)->assertForbidden();
        $this->assertDatabaseHas('bundle_component_allocations', ['bundle_variant_id' => $variant->id, 'remaining' => 4]);

        $this->actingAs($owner)->post(route('products.bundle.recipe', $product), $edit)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('product_bundle_components', [
            'bundle_variant_id' => $variant->id, 'quantity' => 1, 'discount_type' => 'fixed', 'discount_value' => 100,
        ]);
        $this->assertTrue($product->fresh()->bundle_site_auto_publish);
        $this->assertSame(720, $variant->fresh()->buy_price);
    }

    public function test_truncated_payload_is_rejected_before_creating_any_product(): void
    {
        $user=User::factory()->create(['is_active'=>true,'can_access_erp'=>true]);
        $user->assignRole(Role::findOrCreate('Owner','web'));
        $before=Product::count();
        $this->actingAs($user)->postJson(route('products.store'),['product_type'=>'bundle','bundle_form_payload'=>'{"components":['])
            ->assertUnprocessable()->assertJsonValidationErrors('components');
        $this->assertSame($before,Product::count());
    }
}
