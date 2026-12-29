<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, Category, Product, ProductVariant, User, Warehouse, WarehouseSalesLimitRule};
use App\Services\WarehouseSalesLimits;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use App\Support\JalaliDate;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WarehouseSalesLimitsTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;
    private Category $category;
    private Product $product;
    private int $central;
    private array $variants;
    private string $base = '/warehouse/sales-limits';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->reader = User::factory()->create();
        $permission = Permission::firstOrCreate(['key'=>'page.warehouse.sales_limits'], ['name'=>'سهمیه و حدود فروش کالا', 'guard_name'=>'web']);
        $this->reader->permissions()->attach($permission->id);
        $this->category = Category::create(['name'=>'غیربرقیجات']);
        $child = Category::create(['name'=>'گارد', 'parent_id'=>$this->category->id]);
        $this->product = Product::withoutEvents(fn()=>Product::create(['category_id'=>$child->id,'name'=>'گارد تست','sku'=>'LIMIT-P','stock'=>999,'reserved'=>500,'price'=>1000,'is_sellable'=>true]));
        $this->central = Warehouse::firstOrCreate(['type'=>'central'],['name'=>'مرکزی', 'is_active'=>true])->id;
        $other = Warehouse::create(['name'=>'مرجوعی', 'type'=>'return', 'is_active'=>true])->id;
        $this->variants = [];
        foreach ([87,24,7,0] as $i=>$stock) {
            $v = ProductVariant::withoutEvents(fn()=>ProductVariant::create(['product_id'=>$this->product->id,'variant_name'=>'مدل '.$i,'variant_code'=>'LIMIT-'.$i,'stock'=>999,'reserved'=>500,'sell_price'=>1000,'is_active'=>true,'sales_enabled'=>true]));
            $this->variants[] = $v->id;
            DB::table('warehouse_stocks')->insert(['warehouse_id'=>$this->central,'product_id'=>$this->product->id,'product_variant_id'=>$v->id,'quantity'=>$stock]);
            DB::table('warehouse_stocks')->insert(['warehouse_id'=>$other,'product_id'=>$this->product->id,'product_variant_id'=>$v->id,'quantity'=>100]);
        }
        DB::table('warehouse_stocks')->insert(['warehouse_id'=>$this->central,'product_id'=>$this->product->id,'product_variant_id'=>null,'quantity'=>999]);
        $this->actingAs($this->reader->fresh())->withSession(['_token'=>'sales-limit-test-token'])->withHeader('X-CSRF-TOKEN','sales-limit-test-token');
    }

    private function input(array $extra=[]): array
    {
        return array_replace(['level'=>'main','target_id'=>$this->category->id,'allocation'=>'each','mode'=>'percent','percent'=>'10','fixed'=>null,'minimum'=>0,'scope'=>'seller'],$extra);
    }

    private function stockFingerprint(): string
    {
        return hash('sha256',json_encode(array_map(fn($t)=>DB::table($t)->orderBy('id')->get()->toArray(), ['warehouse_stocks','products','product_variants','invoices','preinvoice_draft_reservations'])));
    }

    public function test_preview_uses_canonical_stock_without_double_subtracting_reservations_or_mutating_inventory(): void
    {
        $before=$this->stockFingerprint();
        $this->postJson($this->base.'/preview',$this->input())->assertOk()->assertJsonPath('stock',118)->assertJsonPath('limit',10)->assertJsonPath('count',4)->assertJsonPath('enforced',false)->assertJsonPath('spent',null);
        $this->postJson($this->base.'/preview',$this->input(['allocation'=>'shared']))->assertOk()->assertJsonPath('limit',11);
        $this->getJson($this->base.'/lookup?level=variant&q=LIMIT-0')->assertOk()->assertJsonPath('total',1);
        $this->getJson($this->base.'/lookup?level=product&q=LIMIT-P')->assertOk()->assertJsonPath('total',1)->assertJsonCount(1,'data')->assertJsonPath('has_more',false);
        $this->assertSame($before,$this->stockFingerprint());
    }

    public function test_modes_precision_dates_and_variant_selection(): void
    {
        $this->postJson($this->base.'/preview',$this->input(['level'=>'variant','target_id'=>$this->variants[0],'allocation'=>'shared','percent'=>'۱۲٫۵۰','date_from'=>'۱۴۰۵/۰۹/۰۱','date_to'=>'۱۴۰۵/۰۹/۳۰']))->assertOk()->assertJsonPath('stock',87)->assertJsonPath('limit',10);
        $this->postJson($this->base.'/preview',$this->input(['mode'=>'count','percent'=>null,'fixed'=>'۵']))->assertOk()->assertJsonPath('limit',15);
        $this->postJson($this->base.'/preview',$this->input(['mode'=>'hybrid','fixed'=>5]))->assertOk()->assertJsonPath('limit',7);
        $this->postJson($this->base.'/preview',$this->input(['minimum'=>2]))->assertOk()->assertJsonPath('conflicts',1);
        foreach ([['percent'=>'10.001'],['percent'=>101],['minimum'=>-1],['enforced'=>true],['active'=>true],['date_from'=>'1405/13/01'],['date_from'=>'1405/10/01','date_to'=>'1405/09/01'],['level'=>'sub','target_id'=>$this->category->id]] as $bad) {
            $this->postJson($this->base.'/preview',$this->input($bad))->assertUnprocessable();
        }
    }

    public function test_live_projection_reads_only_saved_keys_in_bulk_and_keeps_the_saved_basis(): void
    {
        $service = app(WarehouseSalesLimits::class);
        $stock = DB::table('warehouse_stocks')->where('warehouse_id', $this->central)
            ->where('product_variant_id', $this->variants[0]);
        $stock->update(['quantity'=>1000]);
        $created = $this->postJson($this->base.'/rules', $this->input(['request_key'=>(string) Str::uuid()]))
            ->assertCreated()->assertJsonPath('snapshot.rows.0.limit', 100)->json();
        $settings = $created['settings'];
        $snapshot = $created['snapshot'];
        $stock->update(['quantity'=>2000]);
        DB::table('warehouse_stocks')->where('warehouse_id', $this->central)
            ->where('product_variant_id', $this->variants[1])->delete();
        $new = ProductVariant::withoutEvents(fn () => ProductVariant::create([
            'product_id'=>$this->product->id, 'variant_name'=>'جدید', 'variant_code'=>'NEW-VARIANT',
            'sell_price'=>10, 'is_active'=>true, 'sales_enabled'=>true,
        ]));
        DB::table('warehouse_stocks')->insert([
            'warehouse_id'=>$this->central, 'product_id'=>$this->product->id,
            'product_variant_id'=>$new->id, 'quantity'=>999,
        ]);
        $before = $this->stockFingerprint();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $live = $service->withCurrentStock($settings, $snapshot, true);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(2, $queries);
        $this->assertStringNotContainsString('sum(', strtolower($queries[1]['query']));
        $this->assertSame(array_column($snapshot['rows'], 'key'), array_column($live['rows'], 'key'));
        $this->assertSame([2000, 0, 7, 0], array_column($live['rows'], 'stock'));
        $this->assertSame([200, 0, 0, 0], array_column($live['rows'], 'remaining'));
        $this->assertSame(2007, $live['stock']);
        $this->assertSame(200, $live['remaining']);
        $this->assertSame(200, $live['limit']);
        $this->assertSame(100, WarehouseSalesLimitRule::findOrFail($created['id'])->snapshot['rows'][0]['limit']);
        $this->assertSame($before, $this->stockFingerprint());
    }

    public function test_live_limits_recompute_hybrid_and_shared_caps_and_minimum_conflicts(): void
    {
        $service = app(WarehouseSalesLimits::class);
        $settings = $this->input(['mode'=>'hybrid', 'fixed'=>6, 'percent_bps'=>1000, 'minimum'=>2]);
        $snapshot = $service->preview($settings);
        $this->assertSame(8, $snapshot['limit']);
        DB::table('warehouse_stocks')->where('warehouse_id', $this->central)
            ->where('product_variant_id', $this->variants[0])->update(['quantity'=>9]);
        $live = $service->withCurrentStock($settings, $snapshot);
        $this->assertSame(2, $live['limit']);
        $this->assertSame(2, $live['conflicts']);
        $settings['allocation'] = 'shared';
        $shared = $service->withCurrentStock($settings, $snapshot);
        $this->assertSame(40, $shared['stock']);
        $this->assertSame(4, $shared['limit']);
        $this->assertSame(4, $shared['remaining']);
        $this->assertSame(0, $shared['conflicts']);
        $this->assertSame([4, 4, 4, 0], array_column($shared['rows'], 'limit'));
        $settings['minimum'] = 5;
        $this->assertSame(1, $service->withCurrentStock($settings, $snapshot)['conflicts']);
        $snapshot['rows'] = [2=>$snapshot['rows'][2]];
        $only = $service->withCurrentStock($settings, $snapshot, true);
        $this->assertSame(1, $only['count']);
        $this->assertSame(7, $only['stock']);
        $this->assertSame(0, $only['limit']);
    }

    public function test_fixed_quota_is_independent_of_stock_when_issuing_but_preview_remains_sellable(): void
    {
        $service = app(WarehouseSalesLimits::class);
        $settings = $this->input(['mode'=>'count', 'fixed'=>5, 'percent_bps'=>null]);
        $snapshot = $service->preview($settings);
        $this->assertSame(15, $snapshot['limit']);
        DB::table('warehouse_stocks')->where('warehouse_id', $this->central)
            ->whereNotNull('product_variant_id')->update(['quantity'=>1]);
        $live = $service->withCurrentStock($settings, $snapshot, true);
        $this->assertSame([5, 5, 5, 5], array_column($live['rows'], 'limit'));
        $this->assertSame(20, $live['limit']);
        $this->assertSame(4, $live['stock']);
        $settings['allocation'] = 'shared';
        $this->assertSame(4, $service->preview($settings)['limit']);
        $this->assertSame(5, $service->withCurrentStock($settings, $snapshot, true)['limit']);
    }

    public function test_multi_variant_range_saves_the_union_in_order_and_uses_one_fixed_shared_cap(): void
    {
        $ids = [$this->variants[1], $this->variants[0]];
        $body = $this->input([
            'level'=>'variant', 'allocation'=>'shared',
            'target_ids'=>[$ids[0], (string) $ids[1], $ids[0]],
            'period'=>'range', 'date_from'=>'۱۴۰۵/۰۹/۰۱', 'date_to'=>'۱۴۰۵/۰۹/۱۵',
            'request_key'=>(string) Str::uuid(),
        ]);
        unset($body['target_id']);
        $before = $this->stockFingerprint();
        $this->postJson($this->base.'/preview', $body)->assertOk()
            ->assertJsonCount(2, 'targets')->assertJsonPath('stock', 111)->assertJsonPath('limit', 11);
        $created = $this->postJson($this->base.'/rules', $body)->assertCreated()
            ->assertJsonPath('settings.target_ids', $ids)->assertJsonPath('settings.target_id', $ids[0])
            ->assertJsonPath('settings.allocation', 'shared')->assertJsonPath('settings.period', 'range')
            ->assertJsonPath('settings.date_from', JalaliDate::toGregorianDate('1405/09/01'))
            ->assertJsonPath('settings.date_to', JalaliDate::toGregorianDate('1405/09/15'))
            ->assertJsonPath('enabled', false)->assertJsonPath('enforced', false)
            ->assertJsonPath('snapshot.targets.0.id', $ids[0])->json();
        $this->assertStringContainsString('LIMIT-1', $created['snapshot']['targets'][0]['name']);
        $this->getJson($this->base.'/rules/'.$created['id'])->assertOk()
            ->assertJsonPath('snapshot.targets', $created['snapshot']['targets']);
        $this->postJson($this->base.'/rules', $body)->assertCreated()->assertJsonPath('id', $created['id']);
        $this->assertSame($before, $this->stockFingerprint());
    }

    public function test_product_union_and_overlapping_descendants_are_counted_once(): void
    {
        $sub = $this->product->category_id;
        $grandchild = Category::create(['name'=>'زیر دسته', 'parent_id'=>$sub]);
        $product = Product::withoutEvents(fn () => Product::create([
            'category_id'=>$grandchild->id, 'name'=>'قاب ساده', 'sku'=>'PLAIN', 'price'=>10, 'is_sellable'=>true,
        ]));
        DB::table('warehouse_stocks')->insert([
            'warehouse_id'=>$this->central, 'product_id'=>$product->id, 'product_variant_id'=>null, 'quantity'=>20,
        ]);
        foreach (['sub'=>[$sub, $grandchild->id], 'product'=>[$this->product->id, $product->id]] as $level=>$targets) {
            $result = $this->postJson($this->base.'/preview', $this->input(['level'=>$level,'target_ids'=>$targets]))
                ->assertOk()->assertJsonPath('stock', 138)->assertJsonPath('limit', 12)
                ->assertJsonPath('count', 5)->assertJsonCount(2,'targets')->json();
            $this->assertSame($targets, array_column($result['targets'], 'id'));
            $this->assertSame(5, count(array_unique(array_column($result['rows'], 'key'))));
        }
    }

    public function test_bulk_selection_retains_filters_across_pages_and_omits_inactive_rows(): void
    {
        for ($i=0; $i<29; $i++) {
            ProductVariant::withoutEvents(fn () => ProductVariant::create([
                'product_id'=>$this->product->id, 'variant_name'=>'متعدد '.$i, 'variant_code'=>'BULK-'.$i,
                'sell_price'=>1000, 'is_active'=>$i !== 0, 'sales_enabled'=>$i !== 1,
            ]));
        }
        $url = $this->base.'/lookup?level=variant&q=BULK&category_id='.$this->category->id;
        $this->getJson($url)->assertOk()->assertJsonCount(25, 'data')
            ->assertJsonPath('has_more', true)->assertJsonPath('total', 27);
        $items = $this->getJson($url.'&all=1')->assertOk()->assertJsonCount(27, 'data')
            ->assertJsonPath('has_more', false)->assertJsonPath('total', 27)->json('data');
        $chooser = $url.'&chooser=1&product_id='.$this->product->id;
        $this->getJson($chooser.'&page=2')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.stock', 0)->assertJsonPath('data.0.id', $items[25]['id'])
            ->assertJsonPath('has_more', false)->assertJsonPath('total', 27);
        $this->getJson($chooser.'&all=1')->assertOk()->assertJsonCount(27, 'data')->assertJsonPath('page', 1);
        $this->assertStringContainsString('BULK-', $items[0]['name']);
        $this->getJson($url.'&all=1&stock_only=1')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($this->base.'/lookup?level=variant&q=BULK_&all=1')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($this->base.'/lookup?level=variant&q=۰&all=1')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson($this->base.'/lookup?level=customer')->assertUnprocessable();
        $this->getJson($this->base.'/lookup?level=seller')->assertUnprocessable();
        $this->postJson($this->base.'/preview', $this->input([
            'level'=>'variant', 'target_ids'=>array_column($items, 'id'),
        ]))->assertOk()->assertJsonPath('targets', $items)->assertJsonPath('count', 27);
    }

    public function test_product_chooser_counts_only_selectable_variants_and_optionally_omits_simple_products(): void
    {
        $search = $this->base.'/lookup?level=product&chooser=1&stock_only=1&with_variants=1&q=LIMIT-';
        foreach (['', '&all=1'] as $suffix) {
            $this->getJson($search.$suffix)->assertOk()->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.variant_count', 3);
        }
        Product::withoutEvents(fn () => Product::create([
            'category_id'=>$this->category->id, 'name'=>'ساده', 'sku'=>'PLAIN', 'price'=>10, 'is_sellable'=>true,
        ]));
        DB::table('product_variants')->where('id', $this->variants[0])->update(['sales_enabled'=>false]);
        DB::table('product_variants')->where('id', $this->variants[1])->update(['is_active'=>false]);
        $before = $this->stockFingerprint();
        $url = $this->base.'/lookup?level=product&chooser=1';
        $this->getJson($url.'&q=PLAIN')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.variant_count', 0);
        $this->getJson($url.'&with_variants=1&all=1')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $this->product->id)->assertJsonPath('data.0.label', 'گارد تست')
            ->assertJsonPath('data.0.name', 'گارد تست · LIMIT-P')->assertJsonPath('data.0.code', 'LIMIT-P')
            ->assertJsonPath('data.0.variant_count', 2);
        $this->getJson($url.'&with_variants=1&q=LIMIT-2')->assertOk()->assertJsonPath('data.0.variant_count', 2);
        $this->getJson($url.'&with_variants=1&q=LIMIT-2&stock_only=1')->assertOk()->assertJsonPath('data.0.variant_count', 1);
        $this->getJson($url.'&with_variants=1&q=LIMIT-3&stock_only=1')->assertOk()->assertJsonPath('total', 0);
        $this->getJson($this->base.'/lookup?level=product&with_variants=1')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonMissingPath('data.0.label')->assertJsonMissingPath('data.0.variant_count');
        $this->assertSame($before, $this->stockFingerprint());
    }

    public function test_variant_chooser_uses_exact_product_even_with_matching_titles_and_reads_central_stock(): void
    {
        $other = Product::withoutEvents(fn () => Product::create([
            'category_id'=>$this->product->category_id, 'name'=>$this->product->name,
            'sku'=>'OTHER-P', 'price'=>10, 'is_sellable'=>true,
        ]));
        ProductVariant::withoutEvents(fn () => ProductVariant::create([
            'product_id'=>$other->id, 'variant_name'=>'مدل 0', 'variant_code'=>'OTHER-V',
            'sell_price'=>10, 'is_active'=>true, 'sales_enabled'=>true,
        ]));
        $category = Category::create(['name'=>'متفرقه']);
        DB::table('warehouse_stocks')->where('warehouse_id', $this->central)
            ->where('product_variant_id', $this->variants[1])->delete();
        $before = $this->stockFingerprint();
        $url = $this->base.'/lookup?level=variant&product_id='.$this->product->id;
        $this->getJson($url)->assertOk()->assertJsonPath('total', 4)
            ->assertJsonMissingPath('data.0.label')->assertJsonMissingPath('data.0.stock');
        $url .= '&chooser=1&all=1';
        $items = $this->getJson($url.'&category_id='.$this->category->id)->assertOk()->assertJsonPath('total', 4)
            ->assertJsonPath('data.0.name', 'گارد تست · مدل 0 · LIMIT-0')
            ->assertJsonPath('data.0.label', 'مدل 0')->assertJsonPath('data.0.code', 'LIMIT-0')->json('data');
        $this->assertSame($this->variants, array_column($items, 'id'));
        $this->assertSame([87, 0, 7, 0], array_column($items, 'stock'));
        $this->getJson($url.'&category_id='.$category->id)->assertOk()->assertJsonPath('total', 0);
        $this->getJson($url.'&stock_only=1')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.1.stock', 7);
        $this->getJson($url.'&q=OTHER-V')->assertOk()->assertJsonPath('total', 0);
        $this->getJson($url.'&q=LIMIT-2')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.stock', 7);
        $this->assertSame($before, $this->stockFingerprint());
    }

    public function test_variant_titles_only_remove_an_exact_product_prefix_in_the_chooser_and_review(): void
    {
        $title = 'گارد اقیانوسی آیفونی';
        DB::table('products')->where('id', $this->product->id)->update(['name'=>$title]);
        $variants = [$title.' IP 7/8', 'IP 15', $title.'ها IP 14', $title];
        foreach ($variants as $index => $variant) {
            DB::table('product_variants')->where('id', $this->variants[$index])->update(['variant_name'=>$variant]);
        }
        $items = $this->getJson($this->base.'/lookup?level=variant&chooser=1&all=1&product_id='.$this->product->id)
            ->assertOk()->json('data');
        $this->assertSame(['IP 7/8', 'IP 15', $title.'ها IP 14', $title], array_column($items, 'label'));
        $names = [$title.' · IP 7/8 · LIMIT-0', $title.' · IP 15 · LIMIT-1',
            $title.' · '.$title.'ها IP 14 · LIMIT-2', $title.' · LIMIT-3'];
        $this->assertSame($names, array_column($items, 'name'));
        $review = $this->postJson($this->base.'/preview', $this->input([
            'level'=>'variant', 'target_ids'=>$this->variants,
        ]))->assertOk()->json('targets');
        $this->assertSame($names, array_column($review, 'name'));
    }

    public function test_chooser_rejects_invalid_ids_and_filters_for_the_wrong_level(): void
    {
        foreach (['variant&product_id=0', 'variant&product_id=99999999', 'variant&product_id[]=1',
            'product&product_id='.$this->product->id, 'variant&chooser=invalid',
            'product&with_variants=invalid', 'variant&with_variants=1'] as $query) {
            $this->getJson($this->base.'/lookup?level='.$query)->assertUnprocessable();
        }
    }

    public function test_rejects_malformed_or_stale_bulk_selections_before_saving(): void
    {
        $one = $this->variants[0];
        DB::table('product_variants')->where('id', $this->variants[1])->update(['sales_enabled'=>false]);
        foreach ([[], null, '1,2', [$one, 0], [$one, true], [$one, ['id'=>$one]], [$one, 999999],
            [$one, $this->variants[1]], [$one, '3.2'], range(1,10001)] as $ids) {
            $this->postJson($this->base.'/preview', $this->input([
                'level'=>'variant', 'target_ids'=>$ids,
            ]))->assertUnprocessable();
        }
        $this->postJson($this->base.'/preview', $this->input([
            'level'=>'main','target_ids'=>[$this->category->id, $this->product->category_id],
        ]))->assertUnprocessable();
        $this->assertSame(0, WarehouseSalesLimitRule::count());
    }

    public function test_large_catalog_supports_ten_thousand_results_without_silent_truncation(): void
    {
        foreach (array_chunk(range(1, 10000), 100) as $batch) {
            DB::table('product_variants')->insert(array_map(fn ($n) => [
                'product_id'=>$this->product->id, 'variant_name'=>'M-'.$n, 'variant_code'=>'MANY-'.$n,
                'sell_price'=>10, 'is_active'=>true, 'sales_enabled'=>true,
            ], $batch));
        }
        $url = $this->base.'/lookup?level=variant&all=1';
        $ids = array_column($this->getJson($url.'&q=MANY')->assertOk()->json('data'), 'id');
        $this->assertCount(10000, $ids);
        $this->postJson($this->base.'/preview', $this->input(['level'=>'variant', 'target_ids'=>$ids]))
            ->assertOk()->assertJsonPath('count', 10000);
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('all');
        $this->postJson($this->base.'/preview', $this->input())->assertUnprocessable();
    }

    public function test_range_has_two_required_inclusive_dates_and_document_rules_remain_independent(): void
    {
        $range = ['period'=>'range', 'date_from'=>'1405/09/01', 'date_to'=>'1405/09/01'];
        foreach (['seller', 'customer', 'company'] as $scope) {
            $this->postJson($this->base.'/preview', $this->input($range + ['scope'=>$scope]))->assertOk();
        }
        foreach ([['period'=>'other'], ['scope'=>'document'], ['date_from'=>null], ['date_to'=>null],
            ['date_to'=>'1405/08/30'], ['date_from'=>'1405/13/01'], ['enabled'=>true], ['enabled_at'=>now()->toDateString()]] as $bad) {
            $this->postJson($this->base.'/preview', $this->input($bad + $range))->assertUnprocessable();
        }
        $this->postJson($this->base.'/rules', $this->input(['scope'=>'document', 'request_key'=>(string) Str::uuid()]))
            ->assertCreated()->assertJsonPath('settings.period', 'day');
        $this->postJson($this->base.'/preview', $this->input(['date_to'=>'0']))->assertUnprocessable();
    }

    public function test_scheduled_activation_keeps_basis_and_archive_restores_a_disabled_rule(): void
    {
        $this->travelTo(Carbon::parse(JalaliDate::toGregorianDate('1405/09/01').' 23:59:59'));
        $body = $this->input([
            'period'=>'range', 'date_from'=>'1405/09/02', 'date_to'=>'1405/09/05',
            'request_key'=>(string) Str::uuid(),
        ]);
        $id = $this->postJson($this->base.'/rules', $body)->assertCreated()->json('id');
        $service = app(WarehouseSalesLimits::class);
        DB::table('warehouse_stocks')->where('warehouse_id', $this->central)->update(['quantity'=>1000]);
        $rule = $service->changeActivation(WarehouseSalesLimitRule::findOrFail($id), $this->reader->id, 1, true);
        $url = $this->base.'/rules/'.$id;
        $this->getJson($url)->assertOk()->assertJsonPath('enabled', true)
            ->assertJsonPath('enforced', false)->assertJsonPath('snapshot.stock', 118);
        $live = $this->getJson($url.'?current=1')->assertOk()->assertJsonPath('snapshot.stock', 118)
            ->assertJsonPath('current.stock', 4000)->assertJsonPath('current.limit', 400)
            ->assertJsonCount(4, 'current.limits')->json('current');
        $this->assertSame(400, array_sum($live['limits']));
        $this->putJson($url, $body + ['version'=>2])->assertConflict();
        $this->travel(1)->second();
        $this->getJson($url)->assertOk()->assertJsonPath('enforced', true);
        $this->travelTo(Carbon::parse(JalaliDate::toGregorianDate('1405/09/05').' 23:59:59'));
        $this->getJson($url)->assertOk()->assertJsonPath('enforced', true);
        $this->travel(1)->second();
        $this->getJson($url)->assertOk()->assertJsonPath('enforced', false);
        $this->postJson($url.'/archive', ['version'=>2, 'archive'=>true])->assertOk()
            ->assertJsonPath('enabled', false)->assertJsonPath('archived', true);
        $this->postJson($url.'/archive', ['version'=>3, 'archive'=>false])->assertOk()
            ->assertJsonPath('enabled', false)->assertJsonPath('archived', false);
        $this->getJson($url)->assertJsonPath('history.2.action', 'enabled');
        $this->expectException(ValidationException::class);
        $service->changeActivation($rule, $this->reader->id, 4, true);
    }

    public function test_legacy_plan_needs_review_but_remains_readable(): void
    {
        $id = $this->postJson($this->base.'/rules', $this->input(['request_key'=>(string) Str::uuid()]))
            ->assertCreated()->json('id');
        $rule = WarehouseSalesLimitRule::findOrFail($id);
        $old = $rule->settings;
        $projection = $rule->snapshot;
        unset($old['period'], $old['target_ids'], $projection['targets']);
        $rule->update(['settings'=>$old, 'snapshot'=>$projection]);
        $this->getJson($this->base.'/rules/'.$id)->assertOk()
            ->assertJsonPath('settings.target_ids', [$this->category->id])
            ->assertJsonPath('snapshot.targets.0.name', $this->category->name)
            ->assertJsonMissingPath('settings.period')->assertJsonPath('enabled', false);
        $this->expectException(ValidationException::class);
        app(WarehouseSalesLimits::class)->changeActivation($rule, $this->reader->id, 1, true);
    }

    public function test_activation_is_explicit_versioned_and_requires_page_access_and_csrf(): void
    {
        $before = $this->stockFingerprint();
        $id = $this->postJson($this->base.'/rules', $this->input(['request_key'=>(string) Str::uuid()]))
            ->assertCreated()->assertJsonPath('enabled', false)->json('id');
        $url = $this->base.'/rules/'.$id.'/activation';
        foreach ([['enabled'=>true], ['version'=>0,'enabled'=>true], ['version'=>1], ['version'=>1,'enabled'=>'invalid']] as $invalid) {
            $this->postJson($url, $invalid)->assertUnprocessable();
        }
        $body = ['version'=>1, 'enabled'=>true];
        $this->withHeader('X-CSRF-TOKEN', 'wrong')->postJson($url, $body)->assertStatus(419);
        $this->withHeader('X-CSRF-TOKEN', 'sales-limit-test-token');
        $this->actingAs(User::factory()->create())->postJson($url, $body)->assertForbidden();
        $this->actingAs($this->reader->fresh());
        $this->postJson($url, $body)->assertOk()->assertJsonPath('enabled', true)
            ->assertJsonPath('enforced', true)->assertJsonPath('version', 2);
        $this->postJson($url, $body)->assertConflict();
        $this->postJson($url, ['version'=>2, 'enabled'=>false])->assertOk()
            ->assertJsonPath('enabled', false)->assertJsonPath('enforced', false)->assertJsonPath('version', 3);
        $this->postJson($this->base.'/rules/'.$id.'/archive', ['version'=>3, 'archive'=>true])->assertOk();
        $this->postJson($url, ['version'=>4, 'enabled'=>true])->assertConflict();
        $this->assertSame(['created','enabled','disabled','archived'],
            DB::table('warehouse_sales_limit_revisions')->where('rule_id',$id)->orderBy('version')->pluck('action')->all());
        $this->assertSame($before, $this->stockFingerprint());
    }

    public function test_validation_errors_explain_the_field_and_conflicting_stock_in_persian(): void
    {
        $this->postJson($this->base.'/preview',$this->input(['percent'=>101]))->assertUnprocessable()->assertJsonPath('errors.percent.0','درصد موجودی نمی‌تواند بیشتر از ۱۰۰ باشد.');
        $this->postJson($this->base.'/preview',$this->input(['minimum'=>'1.5']))->assertUnprocessable()->assertJsonPath('errors.minimum.0','حداقل سفارش باید عدد صحیح باشد؛ مثلاً ۱، بدون اعشار.');
        $this->postJson($this->base.'/preview',$this->input(['date_from'=>'1405/10/01','date_to'=>'1405/09/01']))->assertUnprocessable()->assertJsonPath('errors.date_to.0','تاریخ پایان نباید قبل از تاریخ شروع باشد؛ تاریخ پایان را اصلاح کنید.');
        $errors=$this->postJson($this->base.'/rules',$this->input(['request_key'=>(string)Str::uuid(),'minimum'=>1]))->assertUnprocessable()->json('errors.minimum');
        $this->assertStringContainsString('قانون ذخیره نشد',$errors[0]);
        $this->assertStringContainsString('موجودی ۷ عدد، سقف مجاز ۰ عدد',$errors[1]);
        $this->assertSame(0,WarehouseSalesLimitRule::count());
    }

    public function test_stock_filter_uses_only_sellable_central_variant_rows_and_is_read_only(): void
    {
        $before=$this->stockFingerprint();
        $this->getJson($this->base.'/lookup?level=variant&stock_only=1')->assertOk()->assertJsonPath('total',3);
        $this->getJson($this->base.'/lookup?level=product&stock_only=1&category_id='.$this->category->id)->assertOk()->assertJsonPath('total',1);
        $this->getJson($this->base.'/lookup?level=variant&stock_only=invalid')->assertUnprocessable();
        $this->assertSame($before,$this->stockFingerprint());
        // Neither the parent aggregate nor 100 units per variant in returns may qualify.
        DB::table('warehouse_stocks')->where('warehouse_id',$this->central)->whereNotNull('product_variant_id')->update(['quantity'=>0]);
        $this->getJson($this->base.'/lookup?level=product&stock_only=1')->assertOk()->assertJsonPath('total',0);
        $this->getJson($this->base.'/lookup?level=product&stock_only=0')->assertOk()->assertJsonPath('total',1);
        DB::table('product_variants')->whereIn('id',$this->variants)->update(['stock'=>999]);
        $this->getJson($this->base.'/lookup?level=variant&stock_only=1')->assertOk()->assertJsonPath('total',0);
    }

    public function test_catalog_excludes_inactive_and_automatic_bundles_and_handles_missing_and_nonvariant_stock(): void
    {
        DB::table('product_variants')->where('id',$this->variants[0])->update(['sales_enabled'=>false]);
        DB::table('product_variants')->where('id',$this->variants[1])->update(['is_active'=>false]);
        DB::table('warehouse_stocks')->where('warehouse_id',$this->central)->where('product_variant_id',$this->variants[2])->delete();
        $this->postJson($this->base.'/preview',$this->input())->assertOk()->assertJsonPath('stock',0)->assertJsonPath('count',2);
        $p=Product::withoutEvents(fn()=>Product::create(['category_id'=>$this->category->id,'name'=>'ساده','sku'=>'PLAIN-LIMIT','price'=>1000,'is_sellable'=>true]));
        DB::table('warehouse_stocks')->insert(['warehouse_id'=>$this->central,'product_id'=>$p->id,'product_variant_id'=>null,'quantity'=>41]);
        $this->postJson($this->base.'/preview',$this->input(['level'=>'product','target_id'=>$p->id]))->assertOk()->assertJsonPath('stock',41)->assertJsonPath('limit',4);
        $simpleSearch = $this->base.'/lookup?level=product&chooser=1&stock_only=1&q=PLAIN-LIMIT';
        $this->getJson($simpleSearch)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $p->id)->assertJsonPath('data.0.variant_count', 0);
        $this->getJson($simpleSearch.'&with_variants=1')->assertOk()->assertJsonPath('total', 0);
        DB::table('products')->where('id',$p->id)->update(['is_bundle'=>true,'bundle_stock_mode'=>'automatic']);
        $this->postJson($this->base.'/preview',$this->input(['level'=>'product','target_id'=>$p->id]))->assertOk()->assertJsonPath('count',0);
        $this->getJson($this->base.'/lookup?level=product&q=PLAIN-LIMIT')->assertOk()->assertJsonPath('total',0);
    }

    public function test_saves_fresh_server_snapshot_idempotently_and_keeps_versioned_archive_history(): void
    {
        $before=$this->stockFingerprint();
        $key=(string)Str::uuid();$body=$this->input(['request_key'=>$key,'snapshot'=>['stock'=>99999],'stock'=>99999]);
        $created=$this->postJson($this->base.'/rules',$body)->assertCreated()->assertJsonPath('snapshot.stock',118)->assertJsonPath('version',1)->json();$id=$created['id'];
        $this->postJson($this->base.'/rules',$body)->assertCreated()->assertJsonPath('id',$id);
        $this->assertSame(1,WarehouseSalesLimitRule::count());
        $this->putJson($this->base.'/rules/'.$id,$this->input(['version'=>1,'percent'=>20]))->assertOk()->assertJsonPath('version',2)->assertJsonPath('snapshot.limit',22);
        $this->putJson($this->base.'/rules/'.$id,$this->input(['version'=>1]))->assertConflict();
        $this->postJson($this->base.'/rules/'.$id.'/archive',['version'=>2,'archive'=>true])->assertOk()->assertJsonPath('archived',true);
        $this->getJson($this->base.'/rules')->assertOk()->assertJsonPath('total',0);
        $this->getJson($this->base.'/rules?archive=1')->assertOk()->assertJsonPath('total',1);
        $this->putJson($this->base.'/rules/'.$id,$this->input(['version'=>3]))->assertConflict();
        $this->postJson($this->base.'/rules/'.$id.'/archive',['version'=>3,'archive'=>false])->assertOk()->assertJsonPath('version',4);
        $this->getJson($this->base.'/rules/'.$id)->assertOk()->assertJsonCount(4,'history');
        $original=json_decode(DB::table('warehouse_sales_limit_revisions')->where('rule_id',$id)->where('version',1)->value('settings'),true);
        $this->assertSame(1000,$original['percent_bps']);
        $this->assertSame($before,$this->stockFingerprint());
    }

    public function test_save_recomputes_inventory_and_rejects_conflicts_or_empty_scope(): void
    {
        $this->postJson($this->base.'/preview',$this->input())->assertOk()->assertJsonPath('stock',118);
        DB::table('warehouse_stocks')->where('warehouse_id',$this->central)->where('product_variant_id',$this->variants[0])->update(['quantity'=>17]);
        $this->postJson($this->base.'/rules',$this->input(['request_key'=>(string)Str::uuid()]))->assertCreated()->assertJsonPath('snapshot.stock',48);
        $this->postJson($this->base.'/rules',$this->input(['request_key'=>(string)Str::uuid(),'minimum'=>3]))->assertUnprocessable();
        DB::table('products')->where('id',$this->product->id)->update(['is_sellable'=>false]);
        $this->postJson($this->base.'/rules',$this->input(['request_key'=>(string)Str::uuid()]))->assertUnprocessable();
        $this->assertSame(1,WarehouseSalesLimitRule::count());
    }

    public function test_missing_central_warehouse_fails_without_creating_one(): void
    {
        DB::table('warehouse_stocks')->delete();DB::table('warehouses')->delete();
        $this->postJson($this->base.'/preview',$this->input())->assertUnprocessable();
        $this->assertSame(0,DB::table('warehouses')->count());
    }

    public function test_page_permission_and_csrf_are_required_for_every_endpoint(): void
    {
        $this->get($this->base)->assertOk()->assertSee('سهمیه و حدود فروش کالا')->assertSee('sidebar-sublink',false)->assertSee('role="combobox"',false)->assertSee('id="target" type="hidden"',false)->assertSee('id="wizard-next"',false)->assertSee('data-wizard-panel="3" hidden',false)->assertDontSee('data-tab="management"',false);
        $this->assertFalse(PageAccessCatalog::userCanRoute($this->reader,'preinvoice.create'));
        $this->withHeader('X-CSRF-TOKEN','wrong')->postJson($this->base.'/preview',$this->input())->assertStatus(419);
        $this->withHeader('X-CSRF-TOKEN','sales-limit-test-token');
        $id=$this->postJson($this->base.'/rules',$this->input(['request_key'=>(string)Str::uuid()]))->assertCreated()->json('id');
        $this->actingAs(User::factory()->create());
        foreach ([['GET',''],['GET','/lookup?level=product'],['GET','/rules'],['GET','/rules/999'],['POST','/preview'],['POST','/rules'],['PUT','/rules/999'],['POST','/rules/999/archive']] as [$method,$path]) {
            $this->json($method,$this->base.str_replace('999',(string)$id,$path),$this->input())->assertForbidden();
        }
    }

    public function test_weekly_rule_captures_fixed_basis_and_does_not_reset_on_reactivation(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 10:00:00', 'Asia/Tehran'));
        $this->get($this->base)->assertOk()->assertSee('"weeklyThreshold":5', false);
        PermissionCatalog::syncToDatabase();
        $approver = User::factory()->create(['is_active'=>true,'can_access_erp'=>true,'phone'=>'09120000000']);
        $approver->permissions()->attach(AccessPermission::whereIn('key', [
            'commercial.sales_quota.approve', 'commercial.sales_activity.view',
        ])->pluck('id')->all());
        $body = [
            'level'=>'all_variants', 'allocation'=>'each', 'scope'=>'customer',
            'mode'=>'percent', 'percent'=>'30', 'minimum'=>0, 'period'=>'week', 'start_mode'=>'now',
            'override_enabled'=>true, 'override_approver_user_id'=>$approver->id,
        ];
        $this->postJson($this->base.'/preview', $body)->assertOk()
            ->assertJsonPath('stock', 118)->assertJsonPath('count', 4)
            // 26 of 87, 7 of 24, 2 of 7 and none of the empty variant.
            ->assertJsonPath('limit', 35)->assertJsonPath('zero_count', 1)
            ->assertJsonMissingPath('rows.2.low_stock_exempt')
            ->assertJsonPath('rows.2.limit', 2)->assertJsonPath('rows.2.absolute_limit', 3);
        foreach ([1 => 5, 2 => 4] as $index => $stock) {
            DB::table('warehouse_stocks')->where('warehouse_id', $this->central)
                ->where('product_variant_id', $this->variants[$index])->update(['quantity' => $stock]);
        }
        $this->postJson($this->base.'/preview', $body)->assertOk()
            ->assertJsonMissingPath('rows.1.low_stock_exempt')
            ->assertJsonPath('rows.1.limit', 1)->assertJsonPath('rows.1.absolute_limit', 2)
            ->assertJsonPath('rows.2.low_stock_exempt', true)
            ->assertJsonPath('rows.2.limit', 4)->assertJsonPath('rows.2.absolute_limit', 4);
        $this->postJson($this->base.'/preview', array_replace($body, ['percent'=>'31']))->assertUnprocessable();
        $this->postJson($this->base.'/preview', $body + ['target_id'=>123])->assertUnprocessable();
        $rule = $this->postJson($this->base.'/rules', $body + ['request_key'=>(string) Str::uuid()])
            ->assertCreated()->assertJsonPath('enabled', false)->assertJsonMissingPath('settings.target_id')->json();
        $this->postJson($this->base.'/rules', $body + ['request_key'=>(string) Str::uuid()])->assertConflict();
        $url = $this->base.'/rules/'.$rule['id'].'/activation';
        $period = $this->postJson($url, ['version'=>1,'enabled'=>true])->assertOk()
            ->assertJsonPath('weekly_period.status', 'ready')->json('weekly_period');
        $items = DB::table('warehouse_sales_limit_period_items')->where('period_id', $period['id']);
        $this->assertSame(87, (int) (clone $items)->where('variant_id', $this->variants[0])->value('base_quantity'));
        DB::table('warehouse_stocks')->where('warehouse_id', $this->central)
            ->where('product_variant_id', $this->variants[0])->update(['quantity'=>1000]);
        app(\App\Services\WeeklySalesQuotaPeriod::class)->prepareActive();
        $this->postJson($url, ['version'=>2,'enabled'=>false])->assertOk();
        $this->postJson($url, ['version'=>3,'enabled'=>true])->assertOk()->assertJsonPath('weekly_period.id', $period['id']);
        $this->assertSame(87, (int) (clone $items)->where('variant_id', $this->variants[0])->value('base_quantity'));
        $this->assertSame(4, $items->count());
    }

    public function test_weekly_period_uses_saturday_midnight_tehran(): void
    {
        $before = \Carbon\CarbonImmutable::parse('2026-12-25 23:59:59', 'Asia/Tehran');
        $after = $before->addSecond();
        $this->assertSame('2026-12-19 00:00:00', \App\Services\WeeklySalesQuotaPeriod::weekStart($before)->toDateTimeString());
        $this->assertSame('2026-12-26 00:00:00', \App\Services\WeeklySalesQuotaPeriod::weekStart($after)->toDateTimeString());
    }

}
