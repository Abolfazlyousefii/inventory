<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use App\Models\{Product,ProductVariant,Invoice,WarehouseInboundReceipt,WarehouseInboundReceiptItem,Warehouse};
use App\Services\{BundleComponentStocktakeService,WarehouseStockFlowReportService};
class StocktakeQueueBoundaryTest extends TestCase {
 use RefreshDatabase;
 protected function setUp():void {parent::setUp();
 \Illuminate\Support\Facades\Schema::create('product_bundle_components',function($t){$t->id();$t->integer('bundle_variant_id');$t->integer('component_variant_id');$t->integer('quantity');});
 \Illuminate\Support\Facades\Schema::create('bundle_component_allocations',function($t){$t->id();$t->integer('bundle_variant_id');$t->integer('component_variant_id');$t->integer('remaining');});
 \Illuminate\Support\Facades\Schema::create('site_stock_holds',function($t){$t->id();$t->integer('site_order_id');$t->string('status');$t->integer('invoice_id')->nullable();$t->string('token');$t->timestamps();});
 \Illuminate\Support\Facades\Schema::create('site_stock_hold_lines',function($t){$t->id();$t->integer('hold_id');$t->integer('product_id');$t->integer('variant_id');$t->integer('quantity');$t->timestamps();});
 }
 public function test_cancelled_site_invoice_does_not_protect_stock_but_active_invoice_does():void {
 $p=Product::create(['name'=>'test','sku'=>uniqid(),'price'=>0,'category_id'=>\App\Models\Category::create(['name'=>'test'])->id]);$v=ProductVariant::create(['product_id'=>$p->id,'variant_name'=>'test','variant_code'=>uniqid(),'price'=>0]);
 foreach([['cancelled_at'=>now(),'status'=>'not_shipped'],['cancelled_at'=>null,'status'=>'pending_collection']] as $fields){$i=Invoice::create($fields+['uuid'=>uniqid(),'customer_name'=>'test','total'=>0]);$id=DB::table('site_stock_holds')->insertGetId(['site_order_id'=>$i->id+10000,'status'=>'consumed','invoice_id'=>$i->id,'token'=>uniqid(),'created_at'=>now(),'updated_at'=>now()]);DB::table('site_stock_hold_lines')->insert(['hold_id'=>$id,'product_id'=>$p->id,'variant_id'=>$v->id,'quantity'=>3,'created_at'=>now(),'updated_at'=>now()]);}
 $q=app(BundleComponentStocktakeService::class)->quantitiesByComponent([$v->id]);$this->assertSame(3,$q[$v->id]['site_held']);
 }
 public function test_incoming_queue_is_separate_by_destination_and_excludes_received():void {
 $p=Product::create(['name'=>'test','sku'=>uniqid(),'price'=>0,'category_id'=>\App\Models\Category::create(['name'=>'test'])->id]);$v=ProductVariant::create(['product_id'=>$p->id,'variant_name'=>'test','variant_code'=>uniqid(),'price'=>0]);$central=Warehouse::create(['name'=>'انبار مرکزی','type'=>'central','is_active'=>true]);$returns=Warehouse::create(['name'=>'مرجوعی','type'=>'return','is_active'=>true]);
 foreach([['pending',$central->id,2],['pending',$returns->id,7],['received',$central->id,5]] as [$status,$warehouse,$qty]){$r=WarehouseInboundReceipt::create(['receipt_number'=>uniqid(),'source_type'=>'invoice_cancel','source_id'=>1,'operation_key'=>uniqid(),'status'=>$status,'expected_quantity'=>$qty]);WarehouseInboundReceiptItem::create(['receipt_id'=>$r->id,'product_id'=>$p->id,'product_variant_id'=>$v->id,'expected_quantity'=>$qty,'suggested_warehouse_id'=>$warehouse]);}
 $data=app(WarehouseStockFlowReportService::class)->incomingQueueByVariantIds([$v->id]);$this->assertSame(2,$data->get($v->id)['central']);$this->assertSame(7,$data->get($v->id)['other']);$this->assertCount(2,$data->get($v->id)['documents']);
 }
}
