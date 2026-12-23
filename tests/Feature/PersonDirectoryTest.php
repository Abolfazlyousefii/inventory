<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PersonDirectoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function owner(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Owner', 'web'));

        return $user;
    }

    public function test_directory_loads_fifty_people_at_a_time_and_returns_the_next_batch_without_a_pager(): void
    {
        for ($i = 1; $i <= 63; $i++) {
            Customer::factory()->create([
                'first_name' => 'شخص آزمایشی '.$i,
                'mobile' => '09'.str_pad((string) $i, 9, '0', STR_PAD_LEFT),
            ]);
        }

        $response = $this->actingAs($this->owner())->get(route('persons.index'));

        $response->assertOk()
            ->assertSee('data-person-infinite-scroll', false)
            ->assertSee('data-person-load-sentinel', false);
        $dom = new \DOMDocument();
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(0, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " person-directory-list ")]//*[contains(concat(" ", normalize-space(@class), " "), " pagination ")]')->length);

        $people = $response->viewData('people');
        $this->assertCount(50, $people);
        $this->assertTrue($people->hasMorePages());

        $firstKeys = collect($people->items())->pluck('key')->all();
        $next = $this->getJson(route('persons.index', ['page' => 2, 'fragment' => 1]))
            ->assertOk()
            ->assertJsonStructure(['html', 'next_url', 'count']);
        $nextKeys = [];
        preg_match_all('/data-person-key="([^"]+)"/', $next->json('html'), $matches);
        $nextKeys = $matches[1];

        $this->assertCount(13, $nextKeys);
        $this->assertSame([], array_values(array_intersect($firstKeys, $nextKeys)));
        $this->assertNull($next->json('next_url'));
    }

    public function test_directory_merges_a_unique_normalized_customer_and_supplier_but_keeps_ambiguous_phones_separate(): void
    {
        $customer = Customer::factory()->create([
            'first_name' => 'شخص مشترک',
            'mobile' => '09121234567',
        ]);
        $supplier = Supplier::create([
            'name' => 'تأمین‌کننده مشترک',
            'phone' => '+98 912 123 4567',
        ]);

        $response = $this->actingAs($this->owner())
            ->get(route('persons.index', ['q' => 'شخص مشترک', 'role' => 'both']))
            ->assertOk();

        $people = $response->viewData('people');
        $this->assertCount(1, $people);
        $this->assertSame($customer->id, $people->items()[0]['customer_id']);
        $this->assertSame($supplier->id, $people->items()[0]['supplier_id']);

        $supplierNameSearch = $this->get(route('persons.index', ['q' => 'تأمین‌کننده مشترک', 'role' => 'both']))
            ->assertOk()
            ->viewData('people');
        $this->assertCount(1, $supplierNameSearch);

        Supplier::create([
            'name' => 'تأمین‌کننده با شماره تکراری',
            'phone' => '09121234567',
        ]);

        $ambiguous = $this->get(route('persons.index', ['q' => '09121234567']))
            ->assertOk()
            ->viewData('people');

        $this->assertCount(3, $ambiguous);
    }

    public function test_directory_filters_customer_status_and_owner_without_hiding_supplier_records_from_the_default_view(): void
    {
        $seller = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $active = Customer::factory()->create(['first_name' => 'مشتری فعال']);
        $inactive = Customer::factory()->create(['first_name' => 'مشتری غیرفعال', 'is_active' => false]);
        $unassigned = Customer::factory()->create(['first_name' => 'مشتری بدون مسئول']);
        $active->assignment()->create(['seller_id' => $seller->id]);
        $inactive->assignment()->create(['seller_id' => $seller->id]);
        $supplier = Supplier::create(['name' => 'تأمین‌کننده مستقل']);

        $this->actingAs($this->owner())
            ->get(route('persons.index', ['status' => 'inactive']))
            ->assertOk()
            ->assertSee('مشتری غیرفعال')
            ->assertDontSee('مشتری فعال')
            ->assertDontSee('تأمین‌کننده مستقل');

        $this->get(route('persons.index', ['seller_id' => $seller->id]))
            ->assertOk()
            ->assertSee('مشتری فعال')
            ->assertSee('مشتری غیرفعال')
            ->assertDontSee('مشتری بدون مسئول');

        $this->get(route('persons.index', ['seller_id' => 'unassigned']))
            ->assertOk()
            ->assertSee('مشتری بدون مسئول')
            ->assertDontSee('مشتری فعال');

        $this->get(route('persons.index'))
            ->assertOk()
            ->assertSee('تأمین‌کننده مستقل')
            ->assertSee('data-person-status="inactive"', false)
            ->assertSee('data-person-owner="', false);

        $this->assertDatabaseHas('customer_assignments', [
            'customer_id' => $active->id,
            'seller_id' => $seller->id,
        ]);
        $this->assertModelExists($unassigned);
        $this->assertModelExists($supplier);
    }

    public function test_directory_uses_one_shared_edit_modal_instead_of_one_modal_per_person(): void
    {
        Customer::factory()->count(3)->create();

        $response = $this->actingAs($this->owner())->get(route('persons.index'))->assertOk();

        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, 'id="editPersonModal"'));
        $this->assertStringContainsString('data-person-edit', $html);
        $this->assertStringNotContainsString('editPersonModal1', $html);
        $this->assertStringNotContainsString('editPersonModal2', $html);
    }
    public function test_directory_query_does_not_require_group_by_for_mysql_strict_mode(): void
    {
        $customer = Customer::factory()->create([
            'first_name' => 'مشتری سازگاری دیتابیس',
            'mobile' => '09127778899',
        ]);
        $supplier = Supplier::create([
            'name' => 'تأمین‌کننده سازگاری دیتابیس',
            'phone' => '+98 912 777 8899',
        ]);

        $directoryQueries = [];
        DB::listen(function ($query) use (&$directoryQueries) {
            if (str_contains(strtolower($query->sql), 'person_key')) {
                $directoryQueries[] = strtolower($query->sql);
            }
        });

        $initial = $this->actingAs($this->owner())
            ->get(route('persons.index'))
            ->assertOk();

        $initialPeople = $initial->viewData('people');
        $this->assertCount(1, $initialPeople);
        $this->assertSame($supplier->id, $initialPeople->items()[0]['supplier_id'], json_encode($initialPeople->items()));

        $this->assertNotEmpty($directoryQueries);
        foreach ($directoryQueries as $sql) {
            $this->assertStringNotContainsString('group by person_key', $sql);
            $this->assertLessThan(50000, strlen($sql), 'Person directory SQL must remain compact and must not expand normalized phone expressions repeatedly.');
        }

        $supplierNameSearch = $this->get(route('persons.index', ['q' => 'تأمین‌کننده سازگاری دیتابیس', 'role' => 'both']))
            ->assertOk();
        $supplierNameMatches = $supplierNameSearch->viewData('people');
        $this->assertCount(1, $supplierNameMatches);
        $this->assertSame($customer->id, $supplierNameMatches->items()[0]['customer_id']);
        $this->assertSame($supplier->id, $supplierNameMatches->items()[0]['supplier_id']);
    }

    public function test_directory_hides_owner_and_reservation_columns_and_lists_only_active_assigned_users_in_owner_filter(): void
    {
        $activeSeller = User::factory()->create([
            'name' => 'مسئول فعال فهرست',
            'is_active' => true,
            'can_access_erp' => true,
        ]);
        $inactiveSeller = User::factory()->create([
            'name' => 'مسئول غیرفعال فهرست',
            'is_active' => false,
            'can_access_erp' => true,
        ]);

        $activeCustomer = Customer::factory()->create([
            'first_name' => 'مشتری دارای سطح رزرو',
            'reservation_tier' => 'vip',
        ]);
        $inactiveCustomer = Customer::factory()->create([
            'first_name' => 'مشتری بدون سطح رزرو',
        ]);

        $activeCustomer->assignment()->create(['seller_id' => $activeSeller->id]);
        $inactiveCustomer->assignment()->create(['seller_id' => $inactiveSeller->id]);

        $response = $this->actingAs($this->owner())
            ->get(route('persons.index'))
            ->assertOk();

        $response->assertSee('<label for="personDirectorySeller">مسئول مشتری</label>', false)
            ->assertSee('<option value="'.$activeSeller->id.'">'.$activeSeller->name.'</option>', false)
            ->assertDontSee('<option value="'.$inactiveSeller->id.'">'.$inactiveSeller->name.'</option>', false)
            ->assertDontSee('<th>مسئول مشتری</th>', false)
            ->assertDontSee('سطح رزرو کالا')
            ->assertDontSee('رزرو VIP')
            ->assertSee('ماهیت مانده')
            ->assertSee('مانده حساب (ریال)');
    }

}
