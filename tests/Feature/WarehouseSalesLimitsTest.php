<?php

namespace Tests\Feature;

use App\Models\{Category, Product, ProductVariant, User, Warehouse, WarehouseSalesLimitRule};
use App\Services\WarehouseSalesLimits;
use App\Support\PageAccessCatalog;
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
}
