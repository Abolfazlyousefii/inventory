<?php

namespace Tests\Feature;

use App\Models\{Customer, PreinvoiceOrder, User, WarehouseStock};
use App\Support\{FinanceDocumentVersion, SalesWorkflow};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class SalesFinanceEntryIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::fake();
        config(['sales_workflow.enabled' => true, 'tracking_sms.enabled' => false]);
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(12, 0));
        $this->seller = $this->staff('preinvoices');
        $this->finance = $this->staff('preinvoice_finance_review');
    }

    private function staff(string $page): User
    {
        $key = 'page.sales.'.$page;
        $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
        $permission->forceFill(['key' => $key])->save();
        $role = Role::findOrCreate('finance-entry-'.$page, 'web');
        $role->givePermissionTo($permission);
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => $page === 'preinvoices']);
        $user->assignRole($role);

        return $user;
    }

    public function test_expired_tab_and_detail_only_include_legacy_or_finance_stage_orders(): void
    {
        $this->actingAs($this->finance);
        $orders = [];
        foreach (['manager', 'returned', 'finance', null] as $stage) {
            $orders[$stage ?? 'legacy'] = (new PreinvoiceOrder())->forceFill([
                'uuid' => 'EXPIRED-'.($stage ?? 'legacy'),
                'created_by' => $this->seller->id,
                'seller_id' => $this->seller->id,
                'customer_name' => 'مشتری آزمایشی',
                'customer_mobile' => '09120000000',
                'status' => PreinvoiceOrder::STATUS_RESERVATION_EXPIRED,
                'sales_stage' => $stage,
                'stock_released_at' => now(),
                'total_price' => 1000,
            ]);
            $orders[$stage ?? 'legacy']->save();
        }

        $this->get(route('preinvoice.draft.index', ['tab' => 'expired']))
            ->assertOk()->assertViewHas('expiredCount', 2)
            ->assertSee('EXPIRED-finance')->assertSee('EXPIRED-legacy')
            ->assertDontSee('EXPIRED-manager')->assertDontSee('EXPIRED-returned');
        foreach ($orders as $stage => $order) {
            $response = $this->get(route('preinvoice.draft.finance', $order->uuid));
            if (in_array($stage, ['manager', 'returned'], true)) {
                $response->assertForbidden();
            } else {
                $response->assertOk()->assertDontSee('ویرایش مالی');
            }
        }
    }

    public function test_old_tabs_cannot_edit_or_finalize_a_new_sales_agreement(): void
    {
        $customer = Customer::factory()->create();
        $customer->assignment()->create(['seller_id' => $this->seller->id]);
        $this->actingAs($this->seller)->post(route('preinvoice.draft.save'), largePayloadPost(largePayloadProducts(1), [
            'sales_note' => 'بررسی شرایط پرداخت', 'customer_id' => $customer->id, 'customer_mobile' => $customer->mobile,
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $order = PreinvoiceOrder::with('items')->sole();
        $this->assertSame('manager', $order->sales_stage);
        $financeUrl = route('preinvoice.draft.finance', $order->uuid);
        $editUrl = route('preinvoice.draft.finance.edit', $order->uuid);
        $review = route('sales-workflow.show', $order);
        $this->actingAs($this->finance)->get($financeUrl)->assertForbidden();
        $this->get($editUrl)->assertForbidden();
        $this->actingAs($this->staff('manager_review'))->post(route('sales-workflow.act', [$order, 'approve']), [
            'version' => SalesWorkflow::version($order), 'note' => 'فروش نقدی',
            'quantities' => [$order->items->sole()->id => 2], 'discount' => 0,
            'payment' => ['cash' => 2002, 'rate' => 0, 'cheques' => []],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('finance', $order->refresh()->sales_stage);
        $version = SalesWorkflow::version($order);
        $this->actingAs($this->finance)->get($financeUrl)->assertRedirect($review);
        $this->get($editUrl)->assertRedirect($review);
        $this->get($review)->assertOk()->assertSee('تطبیق دریافت‌های مالی')->assertDontSee('id="financeEditForm"', false);

        $request = [
            'finance_version' => FinanceDocumentVersion::token($order),
            'items' => [['id' => $order->items->sole()->id, 'quantity' => 2, 'price' => 1001]],
            'invoice_discount_type' => 'amount', 'invoice_discount_value' => 100, 'edit_reason' => 'تغییر تخفیف',
        ];
        $this->putJson(route('preinvoice.draft.finance.update', $order->uuid), $request)
            ->assertUnprocessable()->assertJsonValidationErrors('preinvoice');
        foreach (['finance.save-and-finalize', 'finalize', 'cancel', 'return'] as $action) {
            $this->postJson(route('preinvoice.draft.'.$action, $order->uuid), $request + ['reason' => 'اصلاح سند'])->assertStatus(409);
        }
        $this->assertSame($version, SalesWorkflow::version($order->refresh()));
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
    }
}
