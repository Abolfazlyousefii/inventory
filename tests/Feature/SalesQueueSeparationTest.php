<?php

namespace Tests\Feature;

use App\Models\{PreinvoiceOrder, User};
use App\Support\{PageAccessCatalog, PermissionCatalog, SalesWorkflow};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

final class SalesQueueSeparationTest extends TestCase
{
    use RefreshDatabase;

    private const LINKS = [
        'sales-workflow.index' => 'page.sales.manager_review',
        'preinvoice.draft.index' => 'preinvoices.finance.view',
        'vouchers.sales.queue' => 'warehouse.collection.queue.view',
        'warehouse.shipping.index' => 'warehouse.shipping.queue.view',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::fake();
        config(['sales_workflow.enabled' => true, 'sales_workflow.separate_queues' => true,
            'sales_workflow.queue_supervisors' => [], 'sales_workflow.queue_assignments' => []]);
    }

    private function permission(string $key): Permission
    {
        $p = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
        $p->forceFill(['key' => $key])->save();
        return $p;
    }

    private function operator(bool $admin = true): User
    {
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        if ($admin) {
            $user->assignRole(Role::findOrCreate('Admin', 'web'));
        }
        return $user;
    }

    private function order(string $stage, User $seller): PreinvoiceOrder
    {
        $order = new PreinvoiceOrder();
        $order->forceFill(['uuid' => 'TEST-'.$stage, 'created_by' => $seller->id, 'customer_name' => 'نمونه',
            'customer_mobile' => '09120000000', 'total_price' => 1000, 'sales_stage' => $stage,
            'status' => PreinvoiceOrder::STATUS_PENDING_FINANCE, 'stock_frozen_until' => now()->addHours(6)])->save();
        return $order;
    }

    public function test_queue_links_and_requests_follow_specific_assignments_even_for_shared_admins(): void
    {
        $manager = $this->operator();
        $finance = $this->operator();
        $collector = $this->operator();
        $dispatcher = $this->operator(false);
        $owner = $this->operator();
        $other = $this->operator();
        $role = Role::findOrCreate('Org:warehouse.collection', 'web');
        $role->givePermissionTo($this->permission('page.warehouse.collection'));
        $collector->assignRole($role);
        $dispatcher->givePermissionTo($this->permission('page.warehouse.shipping'));
        config(['sales_workflow.queue_supervisors' => [$owner->id],
            'sales_workflow.queue_assignments' => ['page.sales.manager_review' => [$manager->id],
                'page.sales.preinvoice_finance_review' => [$finance->id]]]);
        foreach ([$manager, $finance, $collector, $dispatcher, $owner, $other] as $i => $user) {
            $this->actingAs($user);
            foreach (array_keys(self::LINKS) as $j => $route) {
                $allowed = $i === 4 || $i === $j;
                $this->assertSame($allowed, PageAccessCatalog::userCanRoute($user, $route), "$i/$route");
                $this->assertSame($allowed, PermissionCatalog::userHasPermission($user, self::LINKS[$route]));
                $response = $this->get(route($route));
                if (! $allowed) {
                    $response->assertForbidden();
                    continue;
                }
                $response->assertOk();
                if ($i !== 4) {
                    foreach (array_keys(self::LINKS) as $otherRoute) {
                        if ($route !== $otherRoute) {
                            $response->assertDontSee('href="'.route($otherRoute).'"', false);
                        }
                    }
                }
            }
        }
        $this->assertTrue(PageAccessCatalog::userCanRoute($other, 'settings.index'));
        $this->actingAs($other)->getJson(route('vouchers.sales.queue.data'))->assertForbidden();
        $this->getJson(route('warehouse.shipping.incoming'))->assertForbidden();
        $this->postJson(route('vouchers.sales.queue.receive', 'TEST'))->assertForbidden();
        $this->postJson(route('finance.invoices.reapprove', 'TEST'))->assertForbidden();
        $this->postJson(route('preinvoice.draft.finalize', 'TEST'))->assertForbidden();
    }

    public function test_old_page_numbers_clamp_to_the_last_page_of_the_selected_sales_tab(): void
    {
        $manager = $this->operator();
        config(['sales_workflow.separate_queues' => false]);
        $order = $this->order('manager', $this->operator(false));
        $order->forceFill(['stock_frozen_until' => now()->addHour(), 'sales_terms' => ['cash' => 1000]])->save();
        $this->actingAs($manager);
        foreach (['all', 'returned', 'urgent'] as $filter) {
            $this->get(route('sales-workflow.index', ['filter' => $filter, 'page' => 2]))
                ->assertOk()->assertSee(route('sales-workflow.show', $order), false)
                ->assertViewHas('orders', fn ($list) => $list->currentPage() === 1 && $list->total() === 1);
        }
        $order->forceFill(['sales_stage' => 'finance', 'sales_history' => []])->save();
        $this->get(route('sales-workflow.index', ['filter' => 'archive', 'page' => 999]))
            ->assertOk()->assertSee($order->uuid)->assertDontSee(route('sales-workflow.show', $order), false)
            ->assertViewHas('orders', fn ($list) => $list->currentPage() === 1 && $list->total() === 1);
    }

    public function test_legacy_reapproval_in_details_uses_the_same_permission_as_its_submit_route(): void
    {
        $manager = $this->operator();
        $finance = $this->operator();
        config(['sales_workflow.queue_assignments' => ['page.sales.preinvoice_finance_review' => [$finance->id]]]);
        $invoice = \App\Models\Invoice::create(['uuid' => 'LEGACY', 'customer_name' => 'legacy',
            'status' => \App\Models\Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, 'total' => 1000]);
        $url = route('invoices.show', $invoice->uuid);
        $action = route('finance.invoices.reapprove', $invoice->uuid);
        $this->actingAs($manager)->get($url)->assertOk()->assertDontSee($action, false);
        $this->actingAs($finance)->get($url)->assertOk()->assertSee($action, false);
    }

    public function test_shared_review_links_are_rechecked_after_stage_changes_and_in_older_tabs(): void
    {
        $manager = $this->operator();
        $finance = $this->operator();
        $seller = $this->operator(false);
        config(['sales_workflow.queue_assignments' => [
            'page.sales.manager_review' => [$manager->id],
            'page.sales.preinvoice_finance_review' => [$finance->id],
        ]]);
        $order = $this->order('manager', $seller);
        foreach ([[$finance, 'manager'], [$manager, 'finance']] as [$actor, $stage]) {
            $order->forceFill(['sales_stage' => $stage])->save();
            $this->actingAs($actor)->get(route('sales-workflow.show', $order))->assertForbidden();
            $this->get(route('sales-workflow.print', $order))->assertForbidden();
            $this->post(route('sales-workflow.act', [$order, 'return']), [
                'note' => 'تغییر غیرمجاز', 'version' => SalesWorkflow::version($order),
            ])->assertForbidden();
            $this->get(route('preinvoice.draft.finance', $order->uuid))->assertForbidden();
            $this->assertSame($stage, $order->refresh()->sales_stage);
            $this->get(route('warehouse.reviews.show', $order->uuid))->assertForbidden();
            $this->get(route('warehouse.reviews.print', $order->uuid))->assertForbidden();
            $this->get(route('preinvoice.all.index'))->assertOk()->assertDontSee($order->uuid);
        }
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
    }

    public function test_generic_draft_and_invoice_grants_cannot_open_or_act_in_finance(): void
    {
        $user = $this->operator(false);
        $user->givePermissionTo($this->permission('preinvoices.drafts.view'), $this->permission('invoices.change_status'));
        foreach ([false, true] as $separate) {
            config(['sales_workflow.separate_queues' => $separate]);
            $this->actingAs($user)->get(route('preinvoice.draft.index', ['tab' => 'expired']))->assertForbidden();
            $this->get(route('preinvoice.draft.legacy-credit'))->assertForbidden();
            $this->postJson(route('finance.invoices.reapprove', 'TEST'))->assertForbidden();
        }
    }

    public function test_other_sellers_cannot_print_a_live_agreement_via_the_archive(): void
    {
        $seller = $this->operator(false);
        $peer = $this->operator(false);
        $peer->givePermissionTo($this->permission('page.sales.preinvoices'));
        $order = $this->order('finance', $seller);
        $this->actingAs($peer)->get(route('preinvoice.print', $order->uuid))->assertForbidden();
        $this->get(route('archive.preinvoices.show', ['uuid' => $order->uuid, 'print' => 1]))->assertForbidden();

        $order->forceFill(['status' => PreinvoiceOrder::STATUS_RESERVATION_EXPIRED])->save();
        $admin = $this->operator();
        $this->actingAs($admin)->get(route('preinvoice.draft.edit', $order->uuid))->assertForbidden();
        $this->getJson(route('preinvoice.collaborative.state', $order->uuid))->assertForbidden();
    }
}
