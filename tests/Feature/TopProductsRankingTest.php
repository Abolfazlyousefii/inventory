<?php

namespace Tests\Feature;

use App\Http\Controllers\TopProductsReportController;
use App\Services\TopProductsReportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TopProductsRankingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('categories', function (Blueprint $t) { $t->id(); $t->string('name'); $t->integer('parent_id')->nullable(); });
        Schema::create('invoices', function (Blueprint $t) { $t->id(); $t->integer('preinvoice_order_id')->nullable(); $t->string('status'); $t->timestamp('cancelled_at')->nullable(); $t->timestamp('shipped_at')->nullable(); });
        Schema::create('preinvoice_orders', fn (Blueprint $t) => $t->id());
        Schema::create('products', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('image_path')->nullable(); $t->integer('category_id')->nullable(); });
        Schema::create('product_variants', function (Blueprint $t) { $t->id(); $t->integer('product_id'); $t->string('variant_name'); });
        Schema::create('invoice_items', function (Blueprint $t) { $t->id(); $t->integer('invoice_id'); $t->integer('product_id'); $t->integer('variant_id')->nullable(); $t->integer('quantity'); $t->integer('price'); });
        Schema::create('warehouses', function (Blueprint $t) { $t->id(); $t->string('type'); });
        DB::table('invoices')->insert(['id'=>1,'status'=>'shipped','shipped_at'=>'2026-12-01 10:00:00']);
        foreach ([1=>[10,100],2=>[2,1000],3=>[2,20],4=>[0,100]] as $id=>[$qty,$price]) {
            DB::table('products')->insert(['id'=>$id,'name'=>'Product '.$id]);
            if ($qty) DB::table('invoice_items')->insert(['invoice_id'=>1,'product_id'=>$id,'quantity'=>$qty,'price'=>$price]);
        }
    }

    private function report(array $extra = []): array
    {
        return app(TopProductsReportService::class)->report($extra + ['from'=>'2026-12-01','to'=>'2026-12-10','group'=>'product','metric'=>'quantity']);
    }

    public function test_low_sellers_sort_ascending_and_exclude_unsold_products(): void
    {
        $low=$this->report(['ranking'=>'least']);
        $this->assertSame([2,3,1],array_column($low['rows'],'product_id'));
        $this->assertSame($this->report()['summary'],$low['summary']);
        $this->assertSame([1,2,3],array_column($this->report()['rows'],'product_id'));
    }

    public function test_revenue_ranking_and_empty_period(): void
    {
        $this->assertSame([3,1,2],array_column($this->report(['ranking'=>'least','metric'=>'revenue'])['rows'],'product_id'));
        $this->assertSame([],$this->report(['ranking'=>'least','from'=>'2025-01-01','to'=>'2025-01-02'])['rows']);
    }

    public function test_filter_accepts_least_and_rejects_unknown_mode(): void
    {
        $controller=app(TopProductsReportController::class);
        $this->assertSame('least',$controller->filters(Request::create('/','GET',['ranking'=>'least']))['ranking']);
        $this->expectException(ValidationException::class);
        $controller->filters(Request::create('/','GET',['ranking'=>'unknown']));
    }

    public function test_jalali_period_boundaries_and_persian_inputs(): void
    {
        $controller=app(TopProductsReportController::class);
        foreach ([['month',1405,1,1,'1405/01/01','1405/01/31'],['quarter',1405,1,3,'1405/07/01','1405/09/30'],['year',1403,1,1,'1403/01/01','1403/12/30'],['year',1404,1,1,'1404/01/01','1404/12/29']] as [$period,$year,$month,$quarter,$from,$to]) {
            $f=$controller->filters(Request::create('/','GET',compact('period','year','month','quarter')));
            $this->assertSame($from,$f['date_from']);$this->assertSame($to,$f['date_to']);
        }
        $f=$controller->filters(Request::create('/','GET',['period'=>'month','year'=>'۱۴۰۵','month'=>'۱۲']));
        $this->assertSame('1405/12/01',$f['date_from']);
        $f=$controller->filters(Request::create('/','GET',['period'=>'custom','date_from'=>'۱۴۰۵/۰۵/۰۲','date_to'=>'۱۴۰۵/۰۶/۰۳']));
        $this->assertSame('1405/05/02',$f['date_from']);$this->assertSame('1405/06/03',$f['date_to']);
    }

    public function test_print_and_excel_preserve_least_ranking(): void
    {
        $filters=['date_from'=>'1405/09/01','date_to'=>'1405/09/19','metric'=>'quantity','group'=>'product','ranking'=>'least','category_name'=>'همه','seller_name'=>'همه'];
        $report=$this->report(['ranking'=>'least']);
        $export=new \App\Exports\TopProductsExport($report['rows'],$filters);
        $this->assertSame(['Product 2','Product 3','Product 1'],array_column($export->array(),2));
        $this->assertSame('کم‌فروش‌ترین‌ها',$export->array()[0][11]);
        $this->assertCount(count($export->headings()),$export->array()[0]);
        $html=view('finance.top-products.print',compact('filters','report'))->render();
        $this->assertStringContainsString('کالاهای کم‌فروش',$html);
        $this->assertLessThan(strpos($html,'Product 1'),strpos($html,'Product 2'));
    }

    public function test_dashboard_category_totals_and_zero_filled_trend_preserve_invoice_discounts(): void
    {
        Schema::table('invoices',function(Blueprint $t){$t->integer('invoice_discount_amount')->default(0);$t->integer('shipping_price')->default(0);});
        Schema::table('invoice_items',fn(Blueprint $t)=>$t->integer('line_discount_amount')->default(0));
        DB::table('categories')->insert([['id'=>1,'name'=>'Root','parent_id'=>null],['id'=>2,'name'=>'Child','parent_id'=>1]]);
        DB::table('products')->where('id',1)->update(['category_id'=>2]);
        DB::table('products')->whereIn('id',[2,3])->update(['category_id'=>1]);
        DB::table('invoice_items')->where('product_id',1)->update(['line_discount_amount'=>10]);
        DB::table('invoices')->where('id',1)->update(['invoice_discount_amount'=>101,'shipping_price'=>500]);
        // Neither cancelled invoices nor unshipped sales belong to this projection.
        DB::table('invoices')->insert([['id'=>2,'status'=>'shipped','shipped_at'=>'2026-12-01 11:00:00','cancelled_at'=>'2026-12-02'],['id'=>3,'status'=>'draft','shipped_at'=>'2026-12-01 11:00:00','cancelled_at'=>null]]);
        foreach([2,3] as $id)DB::table('invoice_items')->insert(['invoice_id'=>$id,'product_id'=>1,'quantity'=>100,'price'=>900]);
        $filters=['from'=>'2026-12-01','to'=>'2026-12-10','group'=>'product','metric'=>'revenue'];
        $report=$this->report($filters);
        $dash=app(\App\Services\TopProductsDashboard::class)->build($report,$filters,DB::table('categories')->get());
        $this->assertSame(2929,$report['summary']['revenue']);
        $this->assertSame(14,$report['summary']['quantity']);
        $this->assertSame(1,$report['summary']['invoices']);
        $this->assertCount(1,$dash['groups']);
        $this->assertSame(2929,$dash['groups'][0]['revenue']);
        $this->assertSame(1,$dash['category_roots'][2]);
        $this->assertCount(10,$dash['trend']);
        $this->assertSame(0,$dash['trend'][1]['revenue']);
        $this->assertSame(2929,array_sum(array_column($dash['trend'],'revenue')));
        $this->assertSame(100.0,$dash['concentration']);
    }

    public function test_unsold_stock_excludes_sold_and_parent_variant_totals_but_keeps_cancelled_only_items(): void
    {
        Schema::create('warehouse_stocks',function(Blueprint $t){$t->id();$t->integer('warehouse_id');$t->integer('product_id');$t->integer('product_variant_id')->nullable();$t->integer('quantity');});
        DB::table('warehouses')->insert(['id'=>1,'type'=>'central']);
        DB::table('products')->insert(['id'=>5,'name'=>'Zero stock']);
        DB::table('product_variants')->insert(['id'=>44,'product_id'=>4,'variant_name'=>'Variant']);
        DB::table('warehouse_stocks')->insert([
            ['warehouse_id'=>1,'product_id'=>1,'product_variant_id'=>null,'quantity'=>20],
            ['warehouse_id'=>1,'product_id'=>4,'product_variant_id'=>null,'quantity'=>100],
            ['warehouse_id'=>1,'product_id'=>4,'product_variant_id'=>44,'quantity'=>7],
            ['warehouse_id'=>1,'product_id'=>5,'product_variant_id'=>null,'quantity'=>0],
        ]);
        DB::table('invoices')->insert(['id'=>9,'status'=>'shipped','shipped_at'=>'2026-12-01','cancelled_at'=>'2026-12-02']);
        DB::table('invoice_items')->insert(['invoice_id'=>9,'product_id'=>4,'quantity'=>2,'price'=>10]);
        $report=$this->report();
        $this->assertSame([4],array_column($report['unsold'],'product_id'));
        $this->assertSame(7,$report['unsold'][0]['stock']);
        $this->assertSame(14,$report['summary']['quantity']);
        $this->assertSame(3040,$report['summary']['revenue']);
        $export=new \App\Exports\TopProductsExport($report['unsold'],['sales'=>'unsold','date_from'=>'1405/09/01','date_to'=>'1405/09/10','metric'=>'quantity']);
        $this->assertSame('بدون فروش (بر اساس موجودی)',$export->array()[0][11]);
    }

    public function test_annual_trend_groups_by_jalali_month_and_donut_bounds_categories(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2027-03-21'));
        $rows=[];$categories=[];
        for($i=1;$i<=8;$i++){
            $categories[]=(object)['id'=>$i,'name'=>'Category '.$i,'parent_id'=>null];
            $rows[]=['product_id'=>$i,'category_id'=>$i,'quantity'=>1,'revenue'=>100,'stock'=>null];
        }
        $report=['rows'=>$rows,'summary'=>['quantity'=>8,'revenue'=>800],'trend'=>[['day'=>'2026-12-01','quantity'=>8,'revenue'=>800]]];
        $filters=app(TopProductsReportController::class)->filters(Request::create('/','GET',['period'=>'year','year'=>1405]));
        $dash=app(\App\Services\TopProductsDashboard::class)->build($report,$filters,$categories);
        $this->assertTrue($dash['monthly']);$this->assertCount(12,$dash['trend']);$this->assertCount(6,$dash['groups']);
        $this->assertSame(800,array_sum(array_column($dash['trend'],'revenue')));
        $this->assertSame(800,array_sum(array_column($dash['groups'],'revenue')));
        $this->assertNull($dash['groups'][5]['id']);$this->assertSame(0,$dash['supply_count']);
    }
}
