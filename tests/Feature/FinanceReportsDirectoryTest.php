<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FinanceReportsDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_directory_keeps_financial_reports_without_commissions(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole(Role::findOrCreate('Owner', 'web'));

        $response = $this->actingAs($owner)->get(route('finance.reports.index'));

        $response->assertOk()
            ->assertSee('class="finance-reports-grid"', false)
            ->assertDontSee('اسناد فروش و پورسانت فروشندگان')
            ->assertSee('دریافت‌های نقدی و چکی')->assertSee('کالاهای پرفروش')
            ->assertDontSee(route('finance.seller-sales.index'), false)
            ->assertDontSee(route('finance.reports.sales-visitors'), false)
            ->assertDontSee('داشبورد گزارش مالی')
            ->assertDontSee('finance-report-stats', false)
            ->assertDontSee('name="date_from"', false);

        $this->assertCount(2, $response->viewData('reports'));
        $this->assertStringContainsString(
            '.finance-reports-grid { display: grid; grid-template-columns: repeat(3,minmax(0,1fr));',
            file_get_contents(public_path('css/finance-reports.css'))
        );
    }
}
