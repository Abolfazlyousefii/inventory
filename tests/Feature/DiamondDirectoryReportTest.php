<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerLedger, InvoicePayment, User};
use App\Support\OpenAccountAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

final class DiamondDirectoryReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $this->owner->assignRole(Role::findOrCreate('Admin', 'web'));
        config(['sales_workflow.enabled' => true, 'sales_workflow.open_account_manager_ids' => [$this->owner->id]]);
        $this->actingAs($this->owner);
    }

    private function member(string $name, int $balance, int $limit = 10_000_000_000, ?int $group = null): Customer
    {
        $member = Customer::factory()->create(['name' => $name, 'first_name' => $name, 'last_name' => null,
            'opening_balance' => $balance, 'is_active' => true]);
        OpenAccountAccess::setAllowed($member, $this->owner, true);
        DB::table('sales_credit_policies')->insert(['customer_id' => $member->id, 'changed_by' => $this->owner->id,
            'rate' => 2.5, 'months' => 2, 'limit_rial' => $group ? null : $limit, 'group_id' => $group,
            'manager_note' => 'PRIVATE-MANAGER-NOTE']);
        return $member;
    }

    private function cheque(Customer $customer, int $amount, ?string $state, string $number): void
    {
        $payment = InvoicePayment::create(['method' => 'cheque', 'amount' => $amount, 'customer_id' => $customer->id,
            'paid_at' => today()->subWeek(), 'created_by' => $this->owner->id]);
        $payment->cheque()->create(['amount' => $amount, 'status' => 'registered', 'cheque_number' => $number,
            'due_date' => today()->subDay(), 'collection_state' => $state]);
    }

    public function test_list_and_refresh_read_current_ledgers_and_open_instruments_without_mutating_them(): void
    {
        $first = $this->member('فروشگاه آزمایشی', 11_234_567_891);
        $this->cheque($first, 1250000, 'deposited', '8499876412');
        $this->cheque($first, 850000, 'in_hand', '7199876413');
        $this->cheque($first, 420000, null, '9199876414');
        $this->cheque($first, 125000, 'cleared', '8199876415');
        $url = route('sales-credit.index');
        $this->get($url)->assertOk()->assertViewHas('showCheques', true)
            ->assertSeeText('۱,۱۲۳,۴۵۶,۷۸۹٫۱')->assertSeeText('۱۲۳,۴۵۶,۷۸۹٫۱')
            ->assertSeeText('۲۱۰,۰۰۰')->assertSeeText('۴۲,۰۰۰')->assertSeeText('۶۴۱۲')
            ->assertSeeText('سررسید گذشته')->assertSeeText('نیازمند بررسی')
            ->assertDontSee('PRIVATE-MANAGER-NOTE')->assertDontSee('8499876412')->assertDontSeeText('۶۴۱۵');
        $this->assertDatabaseCount('customer_ledgers', 0);
        CustomerLedger::create(['customer_id' => $first->id, 'type' => 'credit', 'amount' => 2_000_000_000]);
        DB::table('cheques')->update(['collection_state'=>'cleared']);
        $fresh = $this->get($url, ['X-Diamond-Report'=>'1'])->assertOk()->assertViewIs('sales-credit.report')
            ->assertSeeText('۹۲۳,۴۵۶,۷۸۹٫۱')->assertSeeText('۷۶,۵۴۳,۲۱۰٫۹')
            ->assertDontSeeText('۲۱۰,۰۰۰')->assertDontSee('PRIVATE-MANAGER-NOTE')->assertDontSee('diamond-picker');
        $this->assertTrue($fresh->headers->hasCacheControlDirective('no-store'));
        $this->assertDatabaseCount('customer_ledgers', 1);
        $this->assertDatabaseCount('sales_credit_policies', 1);
        $this->assertDatabaseCount('invoice_payments', 4);
        $other = User::factory()->create(['is_active'=>true,'can_access_erp'=>true]);
        $other->assignRole('Admin');
        $this->actingAs($other)->get($url, ['X-Diamond-Report'=>'1'])->assertForbidden()->assertDontSeeText('۹۲۳,۴۵۶,۷۸۹٫۱');
    }

    public function test_shared_ceiling_does_not_duplicate_personal_debt_or_deduct_a_receivable_twice(): void
    {
        $group = DB::table('sales_credit_groups')->insertGetId(['name'=>'گروه آزمایشی',
            'changed_by'=>$this->owner->id, 'limit_rial'=>5_000_000_000]);
        $a = $this->member('شعبه اول', 2_010_000_000, group:$group);
        $b = $this->member('شعبه دوم', 2_730_000_000, group:$group);
        $this->cheque($a, 140000, 'in_hand', '45677123');
        $this->get(route('sales-credit.index'))->assertOk()
            ->assertSeeText('گروه آزمایشی')->assertSeeText('۴۷۴,۰۰۰,۰۰۰')
            ->assertSeeText('۲۶,۰۰۰,۰۰۰')->assertSeeText('سقف مشترک')
            ->assertViewHas('balances', fn ($rows) => $rows[$a->id]['available'] === 260000000 &&
                $rows[$b->id]['available'] === 260000000 && $rows[$b->id]['balance'] === 2730000000);
    }

    public function test_credit_operators_without_cheque_access_cannot_fetch_details(): void
    {
        $member = $this->member('مشتری تست', -500);
        $this->cheque($member, 7123450, 'in_hand', '9876543210');
        $other = User::factory()->create(['is_active'=>true, 'can_access_erp'=>true]);
        $permission = Permission::where('key','page.finance.accounts')->first() ?? Permission::findOrCreate('page.finance.accounts','web');
        $permission->forceFill(['key'=>'page.finance.accounts'])->save();
        $other->givePermissionTo($permission);
        config(['sales_workflow.open_account_manager_ids'=>[$other->id]]);
        $this->actingAs($other)->get(route('sales-credit.index'), ['X-Diamond-Report'=>'1'])->assertOk()
            ->assertViewHas('showCheques',false)->assertViewHas('cheques',[])
            ->assertSeeText('بستانکار')->assertDontSeeText('چک وصول‌نشده')->assertDontSeeText('۷۱۲,۳۴۵');
    }
}
