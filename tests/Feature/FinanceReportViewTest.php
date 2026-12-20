<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FinanceReportViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_user_sees_reports_without_commission_entry(): void
    {
        $response = $this->actingAs($this->owner())
            ->get(route('finance.reports.index'));

        $response->assertOk()
            ->assertSee('گزارش‌های مالی')
            ->assertSee('finance-reports-grid', false)
            ->assertDontSee('اسناد فروش و پورسانت فروشندگان')
            ->assertDontSee('داشبورد گزارش مالی')
            ->assertDontSee('جمع پرداخت‌شده')
            ->assertDontSee(route('finance.seller-sales.index'), false)
            ->assertDontSee(route('finance.reports.sales-visitors'), false)
            ->assertSee('css/finance-reports.css', false)
            ->assertSee('id="appSidebar"', false);
    }

    public function test_user_without_an_allowed_finance_role_is_forbidden(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('finance.reports.index'))
            ->assertForbidden();
    }

    public function test_product_report_prioritizes_chart_and_persian_numbers(): void
    {
        $row=['product_id'=>1,'variant_id'=>0,'name'=>'کالای نمونه','variant_name'=>'','image_path'=>null,'quantity'=>2,'revenue'=>200000,'stock'=>8,'share'=>100];
        $this->mock(\App\Services\TopProductsReportService::class, function ($mock) use ($row) {
            $mock->shouldReceive('report')->once()->andReturn(['rows'=>[$row],'summary'=>['quantity'=>2,'revenue'=>200000,'invoices'=>1,'items'=>1],'trend'=>[],'invoices'=>[],'stock_available'=>true,'undated_invoices'=>0]);
        });
        $response=$this->actingAs($this->owner())->get(route('finance.reports.top-products',['ranking'=>'least']));
        $response->assertOk()->assertSee('۲۰۰٬۰۰۰')->assertSee('id="tp-bars"',false)
            ->assertSee('تحلیل فروش و گردش موجودی')->assertSee('id="tp-donut"',false)->assertSee('id="tp-trend"',false)
            ->assertDontSee('<table',false)->assertDontSee('tp-optional-chart',false)
            ->assertSee('فقط فروش فعال')->assertSee('سرعت فروش')->assertSee('data-chart-mode="least"',false)
            ->assertSee('name="scope"',false)->assertSee('format=print',false)
            ->assertSee('سابقهٔ ناکافی')->assertSee('موجودی راکد')->assertSee('نیازمند تأمین');
    }

    public function test_chart_contains_all_ranked_products_for_progressive_loading(): void
    {
        $rows=[];
        for($i=1;$i<=45;$i++)$rows[]=['product_id'=>$i,'variant_id'=>0,'name'=>'کالا '.$i,'variant_name'=>'','image_path'=>null,'quantity'=>$i,'revenue'=>$i*1000,'stock'=>1,'share'=>1];
        $this->mock(\App\Services\TopProductsReportService::class,function($mock)use($rows){$mock->shouldReceive('report')->once()->andReturn(['rows'=>$rows,'summary'=>['quantity'=>1035,'revenue'=>1035000,'invoices'=>1,'items'=>45],'trend'=>[],'invoices'=>[],'stock_available'=>true,'undated_invoices'=>0]);});
        $response=$this->actingAs($this->owner())->get(route('finance.reports.top-products',['ranking'=>'least']));
        $response->assertOk()->assertSee('id="tp-load-more"',false)->assertSee('id="tp-chart-search"',false);
        $this->assertCount(45,$response->viewData('chart')['bars']);
        $this->assertSame(45,$response->viewData('chart')['bars']->last()['product_id']);
    }

    public function test_product_dashboard_does_not_expand_financial_report_access(): void
    {
        $this->actingAs(User::factory()->create())->get(route('finance.reports.top-products'))->assertForbidden();
        $this->get(route('finance.reports.top-products.detail',['product_id'=>1]))->assertForbidden();
        $this->get(route('finance.reports.top-products.export',['format'=>'xlsx']))->assertForbidden();
    }

    private function owner(): User
    {
        $owner = User::factory()->create();
        $owner->assignRole(Role::findOrCreate('Owner', 'web'));

        return $owner;
    }
}
