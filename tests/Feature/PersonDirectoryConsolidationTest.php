<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PersonDirectoryConsolidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function owner(): User
    {
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $user->assignRole(Role::findOrCreate('Owner', 'web'));

        return $user;
    }

    public function test_customer_balance_and_balance_nature_are_visible_in_the_unified_person_directory(): void
    {
        $debt = Customer::factory()->create(['first_name' => 'مشتری بدهکار', 'opening_balance' => 1000]);
        CustomerLedger::create(['customer_id' => $debt->id, 'type' => 'debit', 'amount' => 500]);
        CustomerLedger::create(['customer_id' => $debt->id, 'type' => 'credit', 'amount' => 200]);

        $credit = Customer::factory()->create(['first_name' => 'مشتری بستانکار', 'opening_balance' => 0]);
        CustomerLedger::create(['customer_id' => $credit->id, 'type' => 'credit', 'amount' => 300]);

        Customer::factory()->create(['first_name' => 'مشتری تسویه', 'opening_balance' => 0]);

        $response = $this->actingAs($this->owner())->get(route('persons.index'))->assertOk();

        $response->assertSee('ماهیت مانده')
            ->assertSee('مانده حساب (ریال)')
            ->assertSee('مشتری بدهکار')
            ->assertSee('مشتری بستانکار')
            ->assertSee('مشتری تسویه')
            ->assertSee('بدهکار')
            ->assertSee('بستانکار')
            ->assertSee('تسویه')
            ->assertSee('1,300')
            ->assertSee('300');
    }

    public function test_unified_person_directory_filters_customers_by_debt_credit_and_settled_balance(): void
    {
        $debt = Customer::factory()->create(['first_name' => 'فقط بدهکار', 'opening_balance' => 100]);
        CustomerLedger::create(['customer_id' => $debt->id, 'type' => 'debit', 'amount' => 200]);

        $credit = Customer::factory()->create(['first_name' => 'فقط بستانکار', 'opening_balance' => 0]);
        CustomerLedger::create(['customer_id' => $credit->id, 'type' => 'credit', 'amount' => 300]);

        Customer::factory()->create(['first_name' => 'فقط تسویه', 'opening_balance' => 0]);

        $this->actingAs($this->owner())
            ->get(route('persons.index', ['balance_status' => 'debt']))
            ->assertOk()
            ->assertSee('فقط بدهکار')
            ->assertDontSee('فقط بستانکار')
            ->assertDontSee('فقط تسویه');

        $this->get(route('persons.index', ['balance_status' => 'credit']))
            ->assertOk()
            ->assertSee('فقط بستانکار')
            ->assertDontSee('فقط بدهکار')
            ->assertDontSee('فقط تسویه');

        $this->get(route('persons.index', ['balance_status' => 'settled']))
            ->assertOk()
            ->assertSee('فقط تسویه')
            ->assertDontSee('فقط بدهکار')
            ->assertDontSee('فقط بستانکار');
    }

    public function test_legacy_customer_page_is_removed_without_redirect_while_preinvoice_customer_api_remains_available(): void
    {
        $this->actingAs($this->owner())
            ->get('/customers')
            ->assertNotFound();

        $this->get('/customers/create')->assertNotFound();

        $customer = Customer::factory()->create(['first_name' => 'مشتری API']);

        $this->getJson('/preinvoice/api/customers?q='.urlencode('مشتری API'))
            ->assertOk()
            ->assertJsonPath('data.customers.0.id', $customer->id);
    }

    public function test_preinvoice_add_customer_link_opens_the_unified_person_form_in_a_new_tab(): void
    {
        $response = $this->actingAs($this->owner())
            ->get(route('preinvoice.create'))
            ->assertOk();

        $response->assertSee(route('persons.index', ['role' => 'customer', 'create' => 'customer']), false)
            ->assertSee('target="_blank"', false)
            ->assertSee('ثبت مشتری جدید');
    }

    public function test_person_directory_does_not_link_to_the_legacy_customer_page_and_uses_vector_stat_icons(): void
    {
        $response = $this->actingAs($this->owner())->get(route('persons.index'))->assertOk();

        $response->assertDontSee('/customers', false)
            ->assertDontSee('مدیریت مشتریان')
            ->assertSee('person-directory-stat-icon', false)
            ->assertSee('<svg', false);
    }
}
