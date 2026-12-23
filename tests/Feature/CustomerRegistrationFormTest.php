<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Customer;
use App\Models\Province;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerRegistrationFormTest extends TestCase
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

    public function test_customer_registration_entry_point_uses_one_customer_form_with_repeatable_phone_fields(): void
    {
        $response = $this->actingAs($this->owner())
            ->get(route('persons.index', ['role' => 'customer', 'create' => 'customer']))
            ->assertOk();

        $response->assertSee('ثبت مشتری جدید')
            ->assertSee('id="personModal"', false)
            ->assertSee('id="person_additional_phones"', false)
            ->assertSee('data-phone-fields', false)
            ->assertSee('data-add-phone', false)
            ->assertSee('name="mobile"', false)
            ->assertSee('استان')
            ->assertSee('شهر')
            ->assertSee('کد پستی')
            ->assertSee('آدرس')
            ->assertSee('نام فروشگاه / شرکت')
            ->assertSee('توضیحات تکمیلی')
            ->assertDontSee('id="type_supplier"', false)
            ->assertDontSee('سطح رزرو کالا')
            ->assertDontSee('شهر (اطلاعات مشتری)');
    }

    public function test_customer_registration_saves_multiple_phones_and_selected_province_city_and_profile_details(): void
    {
        $province = Province::create(['name' => 'گلستان تست', 'slug' => 'golestan-test', 'is_active' => true]);
        $city = City::create([
            'province_id' => $province->id,
            'name' => 'گرگان تست',
            'slug' => 'gorgan-test',
            'is_active' => true,
        ]);

        $this->actingAs($this->owner())->post(route('persons.store'), [
            'name' => 'مشتری چند شماره‌ای',
            'mobile' => '۰۹۱۲۱۱۱۰۰۰۰',
            'additional_phones' => ['+989351110000', '09361110000'],
            'types' => ['customer'],
            'province_id' => $province->id,
            'city_id' => $city->id,
            'postal_code' => '4916612345',
            'address' => 'گرگان، خیابان نمونه',
            'company_name' => 'فروشگاه نمونه',
            'notes' => 'یادداشت داخلی مشتری',
            'description' => 'توضیحات تکمیلی مشتری',
        ])->assertRedirect(route('persons.index'));

        $customer = Customer::query()->where('first_name', 'مشتری چند شماره‌ای')->firstOrFail();

        $this->assertSame('09121110000', $customer->mobile);
        $this->assertSame((int) $province->id, (int) $customer->province_id);
        $this->assertSame((int) $city->id, (int) $customer->city_id);
        $this->assertSame('گرگان تست', $customer->city);
        $this->assertSame('4916612345', $customer->postal_code);
        $this->assertSame('گرگان، خیابان نمونه', $customer->address);
        $this->assertSame('فروشگاه نمونه', $customer->company_name);
        $this->assertSame('یادداشت داخلی مشتری', $customer->notes);
        $this->assertSame('توضیحات تکمیلی مشتری', $customer->extra_description);

        $this->assertDatabaseHas('customer_phones', [
            'customer_id' => $customer->id,
            'phone' => '09121110000',
            'is_primary' => true,
        ]);
        $this->assertDatabaseHas('customer_phones', [
            'customer_id' => $customer->id,
            'phone' => '09351110000',
            'is_primary' => false,
        ]);
        $this->assertDatabaseHas('customer_phones', [
            'customer_id' => $customer->id,
            'phone' => '09361110000',
            'is_primary' => false,
        ]);
        $this->assertSame(1, $customer->phones()->where('is_primary', true)->count());
    }


    public function test_preinvoice_customer_api_creates_additional_phones_and_searches_by_them(): void
    {
        \App\Support\PermissionCatalog::syncToDatabase();
        $seller = User::factory()->create([
            'is_active' => true,
            'can_access_erp' => true,
            'is_seller' => true,
        ]);
        $seller->permissions()->attach(
            \App\Models\AccessPermission::whereIn('key', [
                'customers.create',
                'customers.view',
                'preinvoices.create',
                'page.sales.preinvoices',
            ])->pluck('id')
        );

        $created = $this->actingAs($seller)->postJson(route('api.customers.store'), [
            'customer_name' => 'مشتری API چندشماره',
            'mobile' => '09123456780',
            'additional_phones' => ['09351234567'],
            'company_name' => 'فروشگاه API',
            'notes' => 'یادداشت API',
            'extra_description' => 'توضیحات API',
        ])->assertCreated();

        $customerId = (int) $created->json('data.customer.id');

        $this->assertDatabaseHas('customer_phones', [
            'customer_id' => $customerId,
            'phone' => '09123456780',
            'is_primary' => true,
        ]);
        $this->assertDatabaseHas('customer_phones', [
            'customer_id' => $customerId,
            'phone' => '09351234567',
            'is_primary' => false,
        ]);

        $this->getJson(route('api.customers.search', ['q' => '09351234567']))
            ->assertOk()
            ->assertJsonPath('data.customers.0.id', $customerId);
    }

    public function test_customer_edit_modal_contains_existing_additional_phones_for_the_shared_phone_editor(): void
    {
        $customer = Customer::factory()->create([
            'first_name' => 'مشتری ویرایش چند شماره',
            'mobile' => '09121112222',
        ]);
        $customer->phones()->create(['phone' => '09121112222', 'is_primary' => true]);
        $customer->phones()->create(['phone' => '09351112222', 'is_primary' => false]);

        $response = $this->actingAs($this->owner())
            ->get(route('persons.index'))
            ->assertOk();

        $response->assertSee('data-phone-fields', false)
            ->assertSee('data-phone-list', false)
            ->assertSee('09351112222')
            ->assertSee('"phones"', false);
    }
    public function test_editing_a_legacy_customer_without_location_ids_preserves_its_existing_city_name(): void
    {
        $customer = Customer::factory()->create([
            'first_name' => 'مشتری شهر قدیمی',
            'mobile' => '09121113333',
            'city' => 'گرگان قدیمی',
            'province_id' => null,
            'city_id' => null,
        ]);

        $response = $this->actingAs($this->owner())
            ->get(route('persons.index'))
            ->assertOk();

        $response->assertSee('id="edit_person_legacy_city"', false)
            ->assertSee('گرگان قدیمی');

        $this->actingAs($this->owner())->put(route('persons.update', 'customer-'.$customer->id), [
            'name' => 'مشتری شهر قدیمی',
            'mobile' => '09121113333',
            'types' => ['customer'],
        ])->assertRedirect(route('persons.index'));

        $this->assertSame('گرگان قدیمی', $customer->fresh()->city);
    }

    public function test_person_directory_primary_registration_action_opens_the_same_customer_form_as_preinvoice(): void
    {
        $response = $this->actingAs($this->owner())
            ->get(route('persons.index'))
            ->assertOk();

        $customerFormUrl = route('persons.index', ['role' => 'customer', 'create' => 'customer']);

        $response->assertSee('href="'.e($customerFormUrl).'"', false)
            ->assertSee('ثبت مشتری جدید');

        $this->get($customerFormUrl)
            ->assertOk()
            ->assertSee('id="person_customer_fixed_role"', false)
            ->assertSee('id="person_additional_phones"', false)
            ->assertSee('data-phone-fields', false)
            ->assertSee('نام فروشگاه / شرکت')
            ->assertSee('یادداشت داخلی مشتری');
    }

    public function test_supplier_registration_uses_the_same_shared_modal_in_supplier_mode(): void
    {
        $response = $this->actingAs($this->owner())
            ->get(route('persons.index', ['role' => 'supplier', 'create' => 'supplier']))
            ->assertOk();

        $response->assertSee('id="personModal"', false)
            ->assertSee('id="person_supplier_fixed_role"', false)
            ->assertDontSee('id="person_customer_fixed_role"', false)
            ->assertSee('id="person_additional_phones"', false)
            ->assertSee('id="person_customer_fields"', false)
            ->assertSee('ثبت تأمین‌کننده جدید');

        $this->assertMatchesRegularExpression(
            '/id="person_customer_fields"\s+hidden/',
            $response->getContent()
        );
    }

    public function test_combined_customer_and_supplier_registration_uses_the_same_modal_and_both_roles(): void
    {
        $response = $this->actingAs($this->owner())
            ->get(route('persons.index', ['role' => 'both', 'create' => 'both']))
            ->assertOk();

        $response->assertSee('id="person_customer_fixed_role"', false)
            ->assertSee('id="person_supplier_fixed_role"', false)
            ->assertSee('id="person_additional_phones"', false)
            ->assertSee('ثبت مشتری و تأمین‌کننده');
    }

}
