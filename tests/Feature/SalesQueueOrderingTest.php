<?php

namespace Tests\Feature;

use App\Models\{Invoice, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

final class SalesQueueOrderingTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->operator = User::factory()->create(['name' => 'انباردار نمونه', 'is_active' => true, 'can_access_erp' => true]);
        $role = Role::findOrCreate('collection-staff', 'web');
        $permission = Permission::firstWhere('key', 'page.warehouse.collection')
            ?? Permission::findOrCreate('page.warehouse.collection', 'web');
        $permission->forceFill(['key' => 'page.warehouse.collection'])->save();
        $role->givePermissionTo($permission);
        $this->operator->assignRole($role);
        $this->actingAs($this->operator);
    }

    private function invoice(string $uuid, string $status = Invoice::STATUS_PENDING_COLLECTION, array $attrs = []): Invoice
    {
        return Invoice::create($attrs + [
            'uuid' => $uuid, 'status' => $status, 'customer_name' => 'فروشگاه آزمایشی',
            'customer_mobile' => '09122000000', 'subtotal' => 13500000, 'total' => 13500000,
        ]);
    }

    public function test_initial_page_and_refresh_keep_order_and_search_across_pages(): void
    {
        $this->freezeTime();
        foreach (range(1, 21) as $i) $this->invoice(sprintf('%05d', $i));
        $this->travel(-1)->day();
        $this->invoice('00022');
        $this->travelBack();
        $url = route('vouchers.sales.queue', ['q' => 'آزمایشی', 'page' => 2]);
        $first = $this->get(route('vouchers.sales.queue'))->assertOk();
        $this->assertSame('00021', $first->viewData('invoices')->first()->uuid);
        $first->assertSee('rel="next"', false)->assertDontSee('data-invoice-uuid="00022"', false);
        foreach (['', 'XMLHttpRequest'] as $header) {
            $page = $this->get($url, ['X-Requested-With' => $header])->assertOk()
                ->assertSeeInOrder(['data-invoice-uuid="00001"', 'data-invoice-uuid="00022"'], false)
                ->assertSee('rel="prev"', false)->assertSee('collection-queue.js');
            $this->assertSame(2, substr_count($page->getContent(), 'data-invoice-uuid='));
            $this->assertSame(['q' => 'آزمایشی', 'page' => 2], $page->viewData('context'));
        }
        $this->getJson(route('vouchers.sales.queue.data', ['page'=>2]))->assertOk()
            ->assertJsonPath('rows.0.uuid', '00001')->assertJsonPath('rows.1.uuid', '00022')
            ->assertJsonPath('per_page', 20)->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2)->assertJsonPath('total', 22);
        foreach ([0 => 1, 999 => 50] as $requested => $perPage) {
            $this->getJson(route('vouchers.sales.queue.data', ['per_page' => $requested]))
                ->assertOk()->assertJsonPath('per_page', $perPage);
        }
    }

    public function test_only_collection_statuses_are_active_and_follow_up_tabs_are_read_only(): void
    {
        $this->invoice('05001');
        $this->invoice('05002', Invoice::STATUS_WAREHOUSE_RECEIVED);
        $this->invoice('05003', Invoice::STATUS_COLLECTING, ['collection_started_by' => $this->operator->id]);
        $this->invoice('05004', Invoice::STATUS_PENDING_FINANCE_REAPPROVAL);
        $this->invoice('05005', Invoice::STATUS_READY_TO_SHIP);
        $this->invoice('05006', Invoice::STATUS_SHIPPED);
        $this->invoice('05007', Invoice::STATUS_NOT_SHIPPED);
        $this->invoice('05008', Invoice::STATUS_PENDING_COLLECTION, ['cancelled_at' => now()]);
        $this->invoice('05009', Invoice::STATUS_COLLECTING, ['shipped_at' => now()]);
        config(['sales_workflow.enabled' => true]);
        $this->assertSame(3, app(\App\Services\SalesQueueCounts::class)->forUser($this->operator)['collection']);
        $queue = route('vouchers.sales.queue');
        $this->get($queue)->assertOk()
            ->assertViewHas('counts', ['waiting'=>2, 'collecting'=>1, 'finance'=>1, 'ready'=>1])
            ->assertSeeText('ادامه جمع‌آوری')->assertSeeText('انباردار نمونه')
            ->assertSeeText('شروع جمع‌آوری')->assertSeeText('دریافت انبار')
            ->assertDontSee('complete-collection')->assertDontSee('data-invoice-uuid="05004"', false)
            ->assertDontSee('data-invoice-uuid="05005"', false)->assertDontSee('data-invoice-uuid="05008"', false);
        $this->getJson(route('vouchers.sales.queue.data'))->assertOk()->assertJsonCount(3, 'rows')
            ->assertJsonPath('rows.1.complete_collection_url', null);
        foreach (['finance'=>'05004', 'ready'=>'05005'] as $bucket => $number) {
            $this->get($queue.'?bucket='.$bucket)->assertOk()->assertSee('data-invoice-uuid="'.$number.'"', false)
                ->assertDontSee('data-invoice-uuid="05001"', false)->assertDontSee('complete-collection');
            $this->get(route('vouchers.sales.queue.collect', $number))->assertOk()
                ->assertDontSee('id="cw-form"', false)->assertDontSee('id="cw-finish"', false);
            $this->postJson(route('vouchers.sales.queue.receive', $number))->assertUnprocessable();
        }
        $this->get(route('vouchers.sales.queue.collect', '05006'))->assertRedirect($queue);
        $this->get(route('vouchers.sales.queue.pick-sheet', '05006'))->assertNotFound();
    }

    public function test_filter_accepts_persian_digits_names_and_mobile_and_preserves_a_safe_back_link(): void
    {
        $invoice = $this->invoice('02341', Invoice::STATUS_COLLECTING);
        $this->invoice('04839', Invoice::STATUS_COLLECTING, ['customer_name'=>'نمونه', 'customer_mobile'=>'09000000000']);
        foreach (['۰۲۳۴۱', 'آزمایشی', 'آزمايشي', '+۹۸۹۱۲۲۰۰۰۰۰۰', '٠٩١٢٢٠٠٠٠٠٠'] as $q) {
            $page = $this->get(route('vouchers.sales.queue', ['q'=>$q, 'bucket'=>'collecting', 'page'=>57]))->assertOk();
            $this->assertSame($invoice->id, $page->viewData('invoices')->sole()->id);
            $this->assertSame(1, $page->viewData('counts')['collecting']);
        }
        $this->get(route('vouchers.sales.queue', ['q'=>'%']))->assertOk()->assertSeeText('فاکتوری با این مشخصات پیدا نشد.');
        $this->get(route('vouchers.sales.queue.collect', ['uuid'=>'02341', 'q'=>'۰۲۳۴۱', 'bucket'=>'collecting',
            'return'=>'https://example.invalid/']))->assertOk()->assertSee(route('vouchers.sales.queue', ['bucket'=>'collecting','q'=>'02341']))
            ->assertDontSee('example.invalid')->assertDontSee('۱۳,۵۰۰,۰۰۰');
    }

    public function test_new_warehouse_routes_are_protected_and_print_cannot_switch_to_the_customer_copy(): void
    {
        $invoice = $this->invoice('04844');
        $url = route('vouchers.sales.queue.pick-sheet', $invoice->uuid).'?mode=customer';
        $this->get($url)->assertOk()->assertSeeText('برگه جمع‌آوری و تحویل')->assertDontSeeText('ریال');
        $user = User::factory()->create(['is_active'=>true, 'can_access_erp'=>true]);
        $this->actingAs($user);
        $this->getJson(route('vouchers.sales.queue'))->assertForbidden();
        $this->getJson($url)->assertForbidden();
        $this->getJson(route('vouchers.sales.queue.collect', $invoice->uuid))->assertForbidden();
        $this->postJson(route('vouchers.sales.queue.prepare', $invoice->uuid))->assertForbidden();
        $this->postJson(route('vouchers.sales.queue.complete-collection', $invoice->uuid))->assertForbidden();
    }

    public function test_shipping_archive_stays_separate_and_a_background_refresh_is_never_a_back_link(): void
    {
        $this->operator->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($this->operator->fresh());
        $this->invoice('05678', Invoice::STATUS_SHIPPED);
        $this->invoice('01234');
        $this->get(route('vouchers.sales.shipped'))->assertOk()
            ->assertSeeText('۰۵۶۷۸')->assertDontSeeText('۰۱۲۳۴')->assertDontSee('complete-collection');
        $this->from(route('vouchers.sales.queue.data', ['page'=>1]))->get(route('vouchers.sales.show', '01234'))
            ->assertOk()->assertViewHas('previous', route('vouchers.sales.queue'));
    }
}
