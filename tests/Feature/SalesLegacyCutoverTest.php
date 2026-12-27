<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, CustomerLedger, Invoice, PreinvoiceDraftReservation, PreinvoiceOrder, ShippingMethod, User, WarehouseStock};
use App\Support\{FinanceDocumentVersion, SalesWorkflow};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class SalesLegacyCutoverTest extends TestCase
{
    use RefreshDatabase, VerifiesWarehouseCollection, VerifiesWarehouseDispatch;

    private User $seller;
    private User $finance;
    private Customer $customer;
    private array $rows;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['sales_workflow.enabled' => false, 'tracking_sms.enabled' => false]);
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(12, 0));
        $this->seller = $this->staff('preinvoices');
        $this->finance = $this->staff('preinvoice_finance_review');
        $this->customer = Customer::factory()->create();
        $this->customer->assignment()->create(['seller_id' => $this->seller->id]);
        $this->rows = largePayloadProducts(1);
    }

    private function staff(string $page, string $section = 'sales'): User
    {
        $key = 'page.'.$section.'.'.$page;
        $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
        $permission->forceFill(['key' => $key])->save();
        $role = Role::findOrCreate('cutover-'.$page, 'web');
        $role->givePermissionTo($permission);
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => $page === 'preinvoices']);
        $user->assignRole($role);

        return $user;
    }

    private function payload(array $extra = []): array
    {
        return largePayloadPost($this->rows, $extra + [
            'customer_id' => $this->customer->id, 'customer_mobile' => $this->customer->mobile,
        ]);
    }

    private function activateWithPendingOrder(): PreinvoiceOrder
    {
        $this->actingAs($this->seller)->post(route('preinvoice.draft.save'), $this->payload())
            ->assertRedirect()->assertSessionHasNoErrors();
        $legacy = PreinvoiceOrder::with('items')->sole();
        $this->assertSame(PreinvoiceOrder::STATUS_PENDING_FINANCE, $legacy->status);
        $this->assertNull($legacy->sales_stage);
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
        $this->travel(2)->hours();
        config(['sales_workflow.enabled' => true]);

        return $legacy;
    }

    public function test_automatic_cleanup_preserves_the_legacy_backlog_and_still_expires_new_drafts(): void
    {
        $legacy = $this->activateWithPendingOrder();
        $legacy->forceFill(['status' => PreinvoiceOrder::STATUS_DRAFT])->save();
        $hold = PreinvoiceDraftReservation::where('preinvoice_order_id', $legacy->id)->sole();
        $new = $legacy->replicate(['uuid', 'submission_key', 'draft_token', 'submission_token']);
        $new->uuid = (string) \Illuminate\Support\Str::uuid();
        $new->save();
        config(['sales_workflow.preserve_drafts_through_id' => $legacy->id]);
        $this->travel(25)->hours();
        $result = app(\App\Services\PreinvoiceDraftExpiryService::class)->deleteExpiredDrafts();
        $this->assertSame(1, $result['deleted_drafts']);
        $this->assertModelMissing($new);
        $this->assertModelExists($legacy);
        $this->assertSame($hold->getRawOriginal(), $hold->fresh()->getRawOriginal());
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
    }

    public function test_existing_order_can_complete_finance_collection_and_dispatch_alongside_new_orders(): void
    {
        $legacy = $this->activateWithPendingOrder();
        $hold = PreinvoiceDraftReservation::where('preinvoice_order_id', $legacy->id)->sole();
        $legacyUrl = route('preinvoice.draft.finance', $legacy->uuid);
        $this->post(route('preinvoice.draft.save'), $this->payload(['sales_note' => 'بررسی سفارش جدید']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $new = PreinvoiceOrder::with('items')->where('sales_stage', 'manager')->sole();
        $newUrl = route('sales-workflow.show', $new);
        $this->actingAs($this->finance)->get(route('preinvoice.draft.index'))->assertOk()
            ->assertSee($legacyUrl, false)->assertDontSee($newUrl, false);
        $this->actingAs($this->staff('manager_review'))->get(route('sales-workflow.index'))->assertOk()
            ->assertSee($newUrl, false)->assertDontSee(route('sales-workflow.show', $legacy), false);
        $this->post(route('sales-workflow.act', [$new, 'approve']), [
            'version' => SalesWorkflow::version($new), 'note' => 'فروش نقدی',
            'quantities' => [$new->items->sole()->id => 2], 'discount' => 0,
            'payment' => ['cash' => 2002, 'rate' => 0, 'cheques' => []],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->finance)->get(route('preinvoice.draft.index'))->assertOk()
            ->assertSee($legacyUrl, false)->assertSee($newUrl, false);
        $this->get($legacyUrl)->assertOk()->assertSee(FinanceDocumentVersion::token($legacy));
        $this->assertEquals($legacy->stock_frozen_until, $legacy->fresh()->stock_frozen_until);
        $this->assertSame($hold->getRawOriginal(), $hold->fresh()->getRawOriginal());
        $this->assertSame(996, (int) WarehouseStock::sole()->quantity);
        $this->assertDatabaseCount('customer_ledgers', 0);

        $payload = [
            'intent' => 'save_and_finalize', 'finance_version' => FinanceDocumentVersion::token($legacy),
            'items' => [['id' => $legacy->items->sole()->id, 'quantity' => 2, 'price' => 1001]],
            'product_discounts' => [], 'invoice_discount_type' => 'none', 'invoice_discount_value' => 0,
            'edit_reason' => 'تأیید سفارش قبلی',
            'payments' => [
                ['method' => 'cash', 'amount' => 1000, 'paid_at' => today()->toDateString()],
                ['method' => 'cheque', 'amount' => 1002, 'paid_at' => today()->toDateString(),
                    'cheque_number' => '001230', 'cheque_bank_name' => 'ملت', 'cheque_due_date' => today()->addDays(30)->toDateString()],
            ],
        ];
        foreach ([1, 2] as $attempt) {
            $this->post(route('preinvoice.draft.finance.save-and-finalize', $legacy->uuid), $payload)
                ->assertRedirect()->assertSessionHasNoErrors();
        }
        $invoice = Invoice::sole();
        $this->assertSame($legacy->id, $invoice->preinvoice_order_id);
        $this->assertSame(Invoice::STATUS_PENDING_COLLECTION, $invoice->status);
        $this->assertSame(2002, (int) $invoice->total);
        $this->assertNull($legacy->fresh()->sales_stage);
        $this->assertSame('consumed', $hold->fresh()->release_reason);
        $this->assertSame(2, $invoice->payments()->count());
        $this->assertSame($invoice->payments()->where('method', 'cheque')->sole()->id, Cheque::sole()->invoice_payment_id);
        $this->assertSame(3, CustomerLedger::count());
        foreach (['credit', 'debit'] as $type) {
            $this->assertSame(2002, (int) CustomerLedger::where('customer_id', $this->customer->id)->where('type', $type)->sum('amount'));
        }
        $this->collectAndDispatchLegacyInvoice($invoice);
        $this->assertSame('finance', $new->fresh()->sales_stage);
        $this->assertNull(PreinvoiceDraftReservation::where('preinvoice_order_id', $new->id)->sole()->released_at);
        $this->assertSame(996, (int) WarehouseStock::sole()->quantity);
    }

    private function collectAndDispatchLegacyInvoice(Invoice $invoice): void
    {
        $snapshot = static fn () => collect(['customer_ledgers', 'invoice_payments', 'invoice_payment_allocations', 'cheques'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
        $before = $snapshot();
        $balance = $this->customer->fresh()->balance;
        $this->actingAs($this->staff('collection', 'warehouse'));
        foreach (['receive', 'start-collection', 'complete-collection'] as $action) {
            $this->performCollectionStep($invoice, $action);
        }
        $this->assertSame(Invoice::STATUS_READY_TO_SHIP, $invoice->refresh()->status);
        $method = ShippingMethod::create(['name' => 'باربری', 'dispatch_type' => 'prepaid', 'price' => 500]);
        $this->actingAs($this->staff('shipping', 'warehouse'))
            ->post(route('warehouse.shipping.ship', $invoice->uuid), [
                'shipping_method_id' => $method->id, 'shipping_cost' => 500,
            ] + $this->dispatchDetails($invoice))
            ->assertRedirect(route('warehouse.shipping.receipt', $invoice->uuid))->assertSessionHasNoErrors();
        $this->assertSame(Invoice::STATUS_SHIPPED, $invoice->refresh()->status);
        $this->assertNull($invoice->preinvoiceOrder->sales_stage);
        $this->assertDatabaseHas('dispatch_receipts', ['invoice_id' => $invoice->id, 'freight' => 500, 'charged' => 0]);
        $this->assertSame(2002, (int) $invoice->total);
        $this->assertSame($balance, $this->customer->fresh()->balance);
        $this->assertSame($before, $snapshot());
    }

    public function test_returned_legacy_order_releases_its_hold_and_resubmits_to_manager_with_one_new_hold(): void
    {
        $legacy = $this->activateWithPendingOrder();
        $this->actingAs($this->finance)->post(route('preinvoice.draft.return', $legacy->uuid), ['reason' => 'اصلاح سفارش'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(PreinvoiceOrder::STATUS_RETURNED_TO_SALES, $legacy->fresh()->status);
        $this->assertSame(1000, (int) WarehouseStock::sole()->quantity);
        $this->actingAs($this->seller)->put(route('preinvoice.draft.update', $legacy->uuid),
            $this->payload(['sales_note' => 'اصلاح شد']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('manager', $legacy->refresh()->sales_stage);
        $active = PreinvoiceDraftReservation::where('preinvoice_order_id', $legacy->id)->whereNull('released_at')->sole();
        $this->assertSame('official', $active->reservation_scope);
        $this->assertSame(2, (int) $active->quantity);
        $this->assertEquals($legacy->stock_frozen_until, $active->expires_at);
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('customer_ledgers', 0);
    }
}
