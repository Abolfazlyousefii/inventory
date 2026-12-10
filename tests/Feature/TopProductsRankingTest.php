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
}
