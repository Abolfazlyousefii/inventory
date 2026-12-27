<?php

use App\Models\{Invoice, PreinvoiceOrder, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\{Permission, Role};

uses(RefreshDatabase::class);

it('keeps old and agreed sales in deadline order and isolates every finance tab', function () {
    config(['sales_workflow.enabled' => true]);
    $this->travelTo(now()->startOfDay()->addHours(12));
    $staff = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
    $key = 'page.sales.preinvoice_finance_review';
    $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
    $permission->forceFill(['key' => $key])->save();
    $role = Role::findOrCreate('finance-tab-test', 'web');
    $role->givePermissionTo($permission);
    $staff->assignRole($role);
    $this->actingAs($staff);

    $make = static function (string $code, ?string $stage, int $hours) use ($staff) {
        $order = new PreinvoiceOrder();
        $order->forceFill([
            'uuid' => $code, 'created_by' => $staff->id, 'customer_name' => $code, 'customer_mobile' => '09120000000',
            'status' => $hours > 0 ? PreinvoiceOrder::STATUS_PENDING_FINANCE : PreinvoiceOrder::STATUS_RESERVATION_EXPIRED,
            'stock_frozen_until' => now()->addHours($hours), 'stock_released_at' => $hours > 0 ? null : now(),
            'total_price' => 1000, 'sales_stage' => $stage,
            'sales_terms' => $stage === 'finance' ? ['plan' => ['total' => 1000, 'cash' => 1000, 'cheques' => []]] : null,
        ])->save();
        return $order;
    };
    $old = $make('EARLIER', null, 2);
    $oldUrl = route('preinvoice.draft.finance', $old->uuid);
    $this->get(route('preinvoice.draft.index'))->assertOk()->assertSee('روند قبلی')
        ->assertSee($oldUrl, false)->assertDontSee('تطبیق و ثبت اسناد')->assertDontSee('returnModal');

    $agreed = $make('AGREED', 'finance', 1);
    $make('STILL-MANAGER', 'manager', 2);
    $make('STILL-SELLER', 'returned', 2);
    $make('EXPIRED-ONLY', null, -1);
    $invoice = Invoice::create(['uuid' => 'RECHECK', 'customer_name' => 'RECHECK-ONLY',
        'status' => Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, 'total' => 1000, 'items_updated_at' => now()]);
    $agreedUrl = route('sales-workflow.show', $agreed);
    $this->get(route('preinvoice.draft.index'))->assertOk()->assertSeeInOrder([$agreedUrl, $oldUrl], false)
        ->assertSee('تطبیق و ثبت اسناد')->assertDontSee(route('preinvoice.draft.finance', $agreed->uuid), false)
        ->assertDontSee('STILL-MANAGER')->assertDontSee('STILL-SELLER')->assertDontSee('EXPIRED-ONLY')
        ->assertDontSee('RECHECK-ONLY')->assertDontSee('returnModal')->assertDontSee('cancelModal');
    $this->get(route('preinvoice.draft.index', ['tab' => 'expired']))->assertOk()
        ->assertSee('EXPIRED-ONLY')->assertDontSee('RECHECK-ONLY')->assertDontSee($oldUrl, false)
        ->assertDontSee($agreedUrl, false)->assertDontSee('invoiceChanges'.$invoice->id);
    $this->get(route('preinvoice.draft.index', ['tab' => 'reapprovals']))->assertOk()
        ->assertSee('RECHECK-ONLY')->assertSee(route('finance.invoices.reapprove', $invoice->uuid), false)
        ->assertDontSee('EXPIRED-ONLY')->assertDontSee($oldUrl, false)->assertDontSee($agreedUrl, false);
    $this->get(route('preinvoice.draft.index', ['tab' => 'expired', 'expired_page' => 999, 'preinvoices_page' => 2]))
        ->assertOk()->assertSee('EXPIRED-ONLY')->assertDontSee('RECHECK-ONLY')
        ->assertViewHas('expiredOrders', fn ($list) => $list->currentPage() === 1 && !str_contains($list->url(2), 'preinvoices_page'));
    $this->get(route('preinvoice.draft.index', ['tab' => ['expired'], 'preinvoices_page' => -5]))
        ->assertOk()->assertSee($oldUrl, false)->assertDontSee('EXPIRED-ONLY');
});
