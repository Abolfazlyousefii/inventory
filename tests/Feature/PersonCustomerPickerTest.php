<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\Customer;
use App\Models\Supplier;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PersonCustomerPickerTest extends TestCase
{
    use RefreshDatabase;

    private function seller(): User
    {
        PermissionCatalog::syncToDatabase();

        $seller = User::factory()->create([
            'is_active' => true,
            'can_access_erp' => true,
            'is_seller' => true,
        ]);

        $seller->permissions()->attach(
            AccessPermission::whereIn('key', [
                'customers.create',
                'customers.edit',
                'customers.view',
                'preinvoices.create',
                'page.sales.preinvoices',
            ])->pluck('id')
        );

        return $seller;
    }

    public function test_customer_created_from_person_directory_is_active_owned_by_creator_and_searchable_for_preinvoice(): void
    {
        $seller = $this->seller();

        $this->actingAs($seller)->post(route('persons.store'), [
            'name' => 'مشتری مسیر اشخاص',
            'mobile' => '09123456789',
            'types' => ['customer'],
        ])->assertRedirect(route('persons.index'));

        $customer = Customer::where('mobile', '09123456789')->firstOrFail();

        $this->assertTrue($customer->is_active);
        $this->assertDatabaseHas('customer_assignments', [
            'customer_id' => $customer->id,
            'seller_id' => $seller->id,
        ]);

        $this->actingAs($seller)
            ->getJson(route('api.customers.search', ['q' => '09123456789']))
            ->assertOk()
            ->assertJsonPath('data.customers.0.id', $customer->id)
            ->assertJsonPath('data.customers.0.requires_approval', false);
    }

    public function test_promoting_supplier_person_to_customer_assigns_new_customer_to_editor(): void
    {
        $seller = $this->seller();
        $supplier = Supplier::create([
            'name' => 'تأمین‌کننده مسیر اشخاص',
            'phone' => '09123456780',
        ]);

        $this->actingAs($seller)->put(route('persons.update', 'supplier-'.$supplier->id), [
            'name' => 'مشتری تبدیل‌شده',
            'mobile' => '09123456780',
            'types' => ['customer', 'supplier'],
        ])->assertRedirect(route('persons.index'));

        $customer = Customer::where('mobile', '09123456780')->firstOrFail();

        $this->assertTrue($customer->is_active);
        $this->assertDatabaseHas('customer_assignments', [
            'customer_id' => $customer->id,
            'seller_id' => $seller->id,
        ]);

        $this->actingAs($seller)
            ->getJson(route('api.customers.search', ['q' => '09123456780']))
            ->assertOk()
            ->assertJsonPath('data.customers.0.id', $customer->id)
            ->assertJsonPath('data.customers.0.requires_approval', false);
    }
    public function test_preinvoice_customer_panel_uses_a_compact_inline_add_button_and_keeps_core_draft_controls(): void
    {
        $seller = $this->seller();

        $response = $this->actingAs($seller)
            ->get(route('preinvoice.create'))
            ->assertOk();

        $response->assertSee('ثبت پیش‌فاکتور')
            ->assertDontSee('ثبت سریع کالا با کد ۴ رقمی محصول مادر')
            ->assertSee('ثبت مشتری')
            ->assertSee('aria-hidden="true">＋</span>', false)
            ->assertSee('text-nowrap', false)
            ->assertDontSee('ثبت مشتری جدید در صفحه اشخاص و در تب جداگانه انجام می‌شود')
            ->assertDontSee('جستجو با نام، موبایل یا کد مشتری؛ مشتری همکار نیازمند کد تأیید مسئول اوست.')
            ->assertSee('id="orderForm"', false)
            ->assertSee('id="customer_search_select"', false)
            ->assertSee('id="products_payload"', false)
            ->assertSee('id="customer_reservation_hint"', false);
    }

    public function test_promoting_supplier_to_customer_preserves_all_submitted_phone_numbers(): void
    {
        $seller = $this->seller();
        $supplier = Supplier::create([
            'name' => 'تأمین‌کننده تبدیل چند شماره',
            'phone' => '09123456781',
        ]);

        $this->actingAs($seller)->put(route('persons.update', 'supplier-'.$supplier->id), [
            'name' => 'مشتری تبدیل چند شماره',
            'mobile' => '09123456781',
            'additional_phones' => ['09351234567'],
            'types' => ['customer', 'supplier'],
        ])->assertRedirect(route('persons.index'));

        $customer = Customer::where('mobile', '09123456781')->firstOrFail();

        $this->assertDatabaseHas('customer_phones', [
            'customer_id' => $customer->id,
            'phone' => '09123456781',
            'is_primary' => true,
        ]);
        $this->assertDatabaseHas('customer_phones', [
            'customer_id' => $customer->id,
            'phone' => '09351234567',
            'is_primary' => false,
        ]);
    }

}
