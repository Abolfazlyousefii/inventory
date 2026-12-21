<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use Spatie\Permission\Models\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FinanceReportsDirectoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_directory_keeps_financial_reports_without_commissions(): void
    {
        $owner = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        config(['seller_returns.user_ids' => [$owner->id]]);
        $owner->assignRole(Role::findOrCreate('Owner', 'web'));
        $owner->assignRole(Role::findOrCreate('finance', 'web'));

        $response = $this->actingAs($owner)->get(route('finance.reports.index'));

        $response->assertOk()
            ->assertSee('class="finance-reports-grid"', false)
            ->assertDontSee('اسناد فروش و پورسانت فروشندگان')
            ->assertSee('دریافت‌های نقدی و چکی')->assertSee('تحلیل فروش و گردش موجودی')
            ->assertDontSee(route('finance.seller-sales.index'), false)
            ->assertDontSee(route('finance.reports.sales-visitors'), false)
            ->assertDontSee('ماشین حساب فروش شرایطی')
            ->assertDontSee('تقویم مالی آریا')
            ->assertDontSee(route('finance.reports.payment-calculator.index'), false)
            ->assertDontSee(route('finance.saeidian-cheques.index'), false)
            ->assertSee(route('finance.operations.index'), false)
            ->assertDontSee('داشبورد گزارش مالی')
            ->assertDontSee('finance-report-stats', false)
            ->assertDontSee('name="date_from"', false);

        $response->assertSee(route('finance.reports.seller-returns'), false)->assertSee('فروش و برگشت به تفکیک فروشنده');
        $this->assertCount(4, $response->viewData('reports'));
        $this->assertStringContainsString(
            '.finance-reports-grid { display: grid; grid-template-columns: repeat(3,minmax(0,1fr));',
            file_get_contents(public_path('css/finance-reports.css'))
        );
    }

    public function test_operations_directory_separates_tools_from_reports(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole(Role::findOrCreate('Owner', 'web'));
        $owner->assignRole(Role::findOrCreate('finance', 'web'));

        $this->actingAs($owner)->get(route('finance.operations.index'))
            ->assertOk()
            ->assertSee('عملیات مالی')
            ->assertSee('تقویم مالی آریا')
            ->assertSee('ماشین حساب فروش شرایطی')
            ->assertSee(route('finance.saeidian-cheques.index'), false)
            ->assertSee(route('finance.reports.payment-calculator.index'), false)
            ->assertDontSee('دریافت‌های نقدی و چکی')
            ->assertDontSee('تحلیل فروش و گردش موجودی')
            ->assertSee('class="sidebar-sublink active" href="'.route('finance.operations.index').'"', false);

        $this->get(route('finance.reports.payment-calculator.index'))
            ->assertOk()
            ->assertSee('class="sidebar-sublink active" href="'.route('finance.operations.index').'"', false)
            ->assertDontSee('class="sidebar-sublink active" href="'.route('finance.reports.index').'"', false);
    }

    public function test_operations_preserves_existing_permissions_and_calendar_restriction(): void
    {
        PermissionCatalog::syncToDatabase();
        $reader = User::factory()->create();
        $role = Role::findOrCreate('FinancialDirectoryReader', 'web');
        $role->givePermissionTo(Permission::query()->where('key', 'page.finance.accounts')->firstOrFail());
        $reader->assignRole($role);

        $this->actingAs($reader)->get(route('finance.operations.index'))
            ->assertOk()
            ->assertSee('ماشین حساب فروش شرایطی')
            ->assertDontSee('تقویم مالی آریا')
            ->assertDontSee(route('finance.saeidian-cheques.index'), false);
        $this->get(route('finance.saeidian-cheques.index'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('finance.operations.index'))->assertForbidden();

        $this->assertSame(['page.finance.accounts'], PageAccessCatalog::permissionsForRoute('finance.operations.index'));
        $this->assertSame('finance.reports.view', PermissionCatalog::routePermissions()['finance.operations.index']);
    }
}
