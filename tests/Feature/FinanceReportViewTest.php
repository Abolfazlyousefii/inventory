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

    public function test_product_report_shows_direct_comparison_and_optional_chart(): void
    {
        $row=['product_id'=>1,'variant_id'=>0,'name'=>'کالای نمونه','variant_name'=>'','image_path'=>null,'quantity'=>2,'revenue'=>200000,'stock'=>8,'share'=>100];
        $this->mock(\App\Services\TopProductsReportService::class, function ($mock) use ($row) {
            $mock->shouldReceive('report')->once()->andReturn(['rows'=>[$row],'summary'=>['quantity'=>2,'revenue'=>200000,'invoices'=>1,'items'=>1],'trend'=>[],'invoices'=>[],'stock_available'=>true,'undated_invoices'=>0]);
        });
        $response=$this->actingAs($this->owner())->get(route('finance.reports.top-products',['ranking'=>'least']));
        $response->assertOk()->assertSee('کالای نمونه')->assertSee('200,000')->assertSee('data-product-detail="1"',false)
            ->assertSee('<details class="tp-optional-chart">',false)->assertDontSee('id="tp-ring"',false)
            ->assertSee('فهرست کم‌فروش‌ترین‌ها')->assertSee('موجودی فعلی');
    }

    private function owner(): User
    {
        $owner = User::factory()->create();
        $owner->assignRole(Role::findOrCreate('Owner', 'web'));

        return $owner;
    }
}
