<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SellerReassignmentAudit;
use App\Models\User;
use App\Services\CustomerLedgerService;
use App\Services\SalesDocumentSellerReassignmentService;
use App\Services\SalesPrintDocumentService;
use App\Support\ArchivedUsers;
use App\Support\SiteInvoiceSeller;
use App\Support\InvoiceListReportRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SiteInvoiceSellerTest extends TestCase
{
    use RefreshDatabase;

    private User $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = User::where('username', 'ariya_site')->sole();
        config(['personnel.archived_user_ids' => [$this->site->id]]);
    }

    private function invoice(string $number, ?int $orderId, ?User $seller, ?Customer $customer = null): Invoice
    {
        return Invoice::create([
            'uuid' => $number, 'external_order_id' => $orderId, 'seller_id' => $seller?->id,
            'customer_id' => $customer?->id, 'status' => Invoice::STATUS_PENDING_COLLECTION,
            'subtotal' => 100_620_000, 'total' => 100_620_000,
        ]);
    }

    public function test_archived_site_identity_is_labelled_on_external_invoices_even_when_only_id_and_name_were_loaded(): void
    {
        $invoice = $this->invoice('03148', 5401, $this->site)->fresh(['seller:id,name']);

        $this->assertArrayNotHasKey('username', $invoice->seller->getAttributes());
        $this->assertTrue($invoice->isUnassignedSiteSale());
        $this->assertSame('فروش از طریق سایت', $invoice->sellerDisplayName());
        $this->assertSame('فروش از طریق سایت', InvoiceListReportRow::values($invoice, [], 1)[4]);
        $this->assertSame('فروش از طریق سایت', app(SalesPrintDocumentService::class)->invoiceData($invoice)['seller']);
        $this->assertSame($this->site->id, $invoice->effective_seller_id);
        $this->assertFalse(User::activeErpUsers()->whereKey($this->site->id)->exists());
        $this->assertFalse($this->invoice('03149', null, $this->site)->isUnassignedSiteSale());
    }

    public function test_legacy_web_order_without_a_seller_is_not_confused_with_an_unassigned_internal_invoice(): void
    {
        $web = $this->invoice('03149', 5402, null);
        $this->assertTrue($web->isUnassignedSiteSale());
        $this->assertSame('فروش از طریق سایت', $web->sellerDisplayName());
        $this->assertNull($web->effective_seller_id);

        foreach ([null, 0] as $orderId) {
            $internal = new Invoice(['external_order_id' => $orderId]);
            $this->assertFalse($internal->isUnassignedSiteSale());
            $this->assertNotSame('فروش از طریق سایت', $internal->sellerDisplayName());
        }
    }

    public function test_real_former_employee_remains_masked_even_on_a_site_order(): void
    {
        $former = User::factory()->create(['name' => 'همکار آزمایشی', 'is_seller' => true, 'is_active' => false]);
        config(['personnel.archived_user_ids' => [$this->site->id, $former->id]]);

        foreach (['03150' => 5403, '03151' => null] as $number => $orderId) {
            $invoice = $this->invoice($number, $orderId, $former)->fresh(['seller:id,name']);
            $this->assertFalse($invoice->isUnassignedSiteSale());
            $this->assertSame(ArchivedUsers::LABEL, $invoice->sellerDisplayName());
        }
    }

    public function test_site_assignment_link_and_form_use_real_permissions_and_reject_a_stale_transfer(): void
    {
        $this->withoutVite();
        $manager = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => false]);
        $manager->assignRole(Role::findOrCreate('Admin', 'web'));
        $sales = User::factory()->count(2)->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => true]);
        $invoice = $this->invoice('03148', 101, $this->site, Customer::factory()->create());
        $dataUrl = route('invoices.data', ['order_code' => $invoice->uuid]);
        $edit = route('invoices.edit', $invoice->uuid);
        $action = route('invoices.reassign-seller', $invoice->uuid);
        $input = ['reason' => 'ارجاع سفارش سایت', 'assign_site_sale' => '1'];

        $this->actingAs($sales[0])->post($action, $input + ['seller_id' => $sales[0]->id])->assertForbidden();
        $this->actingAs($manager);
        $rows = $this->getJson($dataUrl)->assertOk()->json();
        foreach (['desktop_html', 'mobile_html'] as $key) {
            $this->assertStringContainsString(SiteInvoiceSeller::LABEL, $rows[$key]);
            $this->assertStringContainsString($edit.'#invoice-seller-assignment', $rows[$key]);
            $this->assertStringNotContainsString(ArchivedUsers::LABEL, $rows[$key]);
        }
        $this->get(route('invoices.show', $invoice->uuid))->assertOk()->assertSee(SiteInvoiceSeller::LABEL)->assertSee('انتقال به فروشنده');
        $this->get($edit)->assertOk()->assertSee('name="assign_site_sale"', false)
            ->assertSee(SiteInvoiceSeller::LABEL)->assertDontSee('name="sync_preinvoice"', false);
        $this->postJson($action, $input + ['seller_id' => $manager->id])->assertUnprocessable();
        $this->postJson($action, $input + ['seller_id' => $this->site->id])->assertUnprocessable();
        $this->postJson($action, ['seller_id' => $sales[0]->id])->assertUnprocessable();
        $this->assertSame($this->site->id, $invoice->fresh()->seller_id);
        $this->from($edit)->post($action, $input + ['seller_id' => $sales[0]->id])->assertRedirect($edit);
        $this->postJson($action, $input + ['seller_id' => $sales[1]->id])->assertUnprocessable();
        $this->assertSame($sales[0]->id, $invoice->fresh()->seller_id);
        $this->assertDatabaseCount(SellerReassignmentAudit::class, 1);
        $after = $this->getJson($dataUrl)->assertOk()->json('desktop_html');
        $this->assertStringContainsString(e($sales[0]->name), $after);
        $this->assertStringNotContainsString('انتقال به فروشنده', $after);
    }

    public function test_joined_reports_and_invoice_display_agree_without_unmasking_real_former_staff(): void
    {
        $former = User::factory()->create();
        $seller = User::factory()->create();
        config(['personnel.archived_user_ids' => [$this->site->id, $former->id]]);
        $invoices = [
            $this->invoice('03148', 101, $this->site),
            $this->invoice('03149', 102, null),
            $this->invoice('03150', 103, $former),
            $this->invoice('03151', 104, $seller),
            $this->invoice('03152', null, $former),
        ];
        $labels = DB::table('invoices as i')->leftJoin('users as s', 's.id', '=', 'i.seller_id')
            ->selectRaw('i.id, '.SiteInvoiceSeller::nameSql('i', 's').' AS label')->pluck('label', 'id');
        foreach ($invoices as $invoice) {
            $this->assertSame($invoice->sellerDisplayName(), $labels[$invoice->id]);
        }
    }

    public function test_transfer_changes_the_selected_seller_and_audits_it_without_changing_site_link_customer_or_finances(): void
    {
        $actor = User::factory()->create();
        $seller = User::factory()->create([
            'name' => 'فروشندهٔ مقصد', 'is_seller' => true, 'is_active' => true, 'can_access_erp' => true,
        ]);
        $customer = Customer::factory()->create(['site_customer_id' => 4031]);
        $customer->assignment()->create(['seller_id' => $actor->id]);
        $invoice = $this->invoice('03148', 5401, $this->site, $customer);
        $other = $this->invoice('03149', 5402, $this->site, $customer);
        app(CustomerLedgerService::class)->syncInvoiceDebit($invoice);
        $invoice->payments()->create([
            'customer_id' => $customer->id, 'method' => 'online', 'amount' => $invoice->total,
            'payment_identifier' => 'TEST-5401', 'paid_at' => now(),
        ]);

        $unchanged = fn () => [
            $customer->fresh()->getAttributes(),
            $customer->assignment()->sole()->getAttributes(),
            $customer->fresh()->balance,
            $other->fresh()->getAttributes(),
            DB::table('invoice_payments')->orderBy('id')->get()->toJson(),
            DB::table('customer_ledgers')->orderBy('id')->get()->toJson(),
            $invoice->fresh()->only(['uuid', 'external_order_id', 'customer_id', 'status', 'subtotal', 'total']),
        ];
        $before = $unchanged();
        $reason = 'ارجاع سفارش سایت به فروشنده';
        app(SalesDocumentSellerReassignmentService::class)->reassignInvoiceSeller($invoice, $seller, $actor, $reason);

        $assigned = $invoice->fresh(['seller:id,name']);
        $this->assertSame($seller->id, $assigned->effective_seller_id);
        $this->assertFalse($assigned->isUnassignedSiteSale());
        $this->assertSame($seller->name, $assigned->sellerDisplayName());
        $this->assertSame($seller->name, InvoiceListReportRow::values($assigned, [], 1)[4]);
        $this->assertSame($seller->name, app(SalesPrintDocumentService::class)->invoiceData($assigned)['seller']);
        $this->assertSame(100_620_000, $assigned->allocatedPaymentTotal());
        $this->assertSame('فروش از طریق سایت', $other->fresh()->sellerDisplayName());
        $this->assertSame($before, $unchanged());
        $this->assertDatabaseCount(SellerReassignmentAudit::class, 1);
        $this->assertDatabaseHas(SellerReassignmentAudit::class, [
            'invoice_id' => $invoice->id, 'old_seller_id' => $this->site->id, 'new_seller_id' => $seller->id,
            'changed_by' => $actor->id, 'reason' => $reason,
        ]);
    }
}
