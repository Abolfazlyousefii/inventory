<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SellerReassignmentAudit;
use App\Models\SiteInvoiceResponsibility;
use App\Models\User;
use App\Services\CustomerLedgerService;
use App\Services\SalesDocumentSellerReassignmentService;
use App\Services\SalesPrintDocumentService;
use App\Support\ArchivedUsers;
use App\Support\SiteInvoiceSeller;
use App\Support\InvoiceListReportRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    public function test_invoice_pages_show_site_responsibility_without_offering_direct_seller_transfers(): void
    {
        $this->withoutVite();
        $manager = User::factory()->create(['name' => 'مدیر نمونه', 'is_active' => true, 'can_access_erp' => true]);
        $manager->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($manager);

        $customer = Customer::factory()->create();
        $site = $this->invoice('03148', 101, $this->site, $customer);
        $seller = User::factory()->create(['name' => 'فروشنده نمونه', 'is_active' => true, 'can_access_erp' => true, 'is_seller' => true]);
        $internal = $this->invoice('03149', null, $seller, $customer);
        DB::table('site_invoice_responsibilities')->insert([
            'invoice_id' => $site->id, 'user_id' => $manager->id, 'created_at' => now(),
        ]);

        foreach ([$site, $internal] as $invoice) {
            $isSite = $invoice->is($site);
            $rows = $this->getJson(route('invoices.data', ['order_code' => $invoice->uuid]))->assertOk()->json();
            $pages = [
                $rows['desktop_html'], $rows['mobile_html'],
                $this->get(route('invoices.show', $invoice->uuid))->assertOk()->getContent(),
                $this->get(route('invoices.edit', $invoice->uuid))->assertOk()->getContent(),
            ];
            foreach ($pages as $html) {
                $this->assertStringContainsString($isSite ? SiteInvoiceSeller::LABEL : $seller->name, $html);
                $this->assertSame($isSite, str_contains($html, 'مسئول '.$manager->name));
                $this->assertStringNotContainsString('invoice-seller-assignment', $html);
                $this->assertStringNotContainsString('انتقال به فروشنده', $html);
                $this->assertStringNotContainsString('تغییر فروشنده', $html);
                $this->assertStringNotContainsString('/reassign-seller', $html);
            }
        }

        $input = ['reason' => 'تغییر آزمایشی', 'seller_id' => $seller->id];
        $this->postJson('/invoices/'.$site->uuid.'/reassign-seller', $input)->assertNotFound();
        $this->postJson('/invoices/bulk/reassign-seller', $input + ['invoice_ids' => [$site->id]])->assertNotFound();
        $this->assertSame($this->site->id, $site->fresh()->seller_id);
        $this->assertDatabaseCount(SellerReassignmentAudit::class, 0);
    }

    public function test_site_responsibility_is_visible_only_to_its_owner_and_transfers_through_commercial_documents(): void
    {
        $this->withoutVite();
        $manager = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => false]);
        $manager->assignRole(Role::findOrCreate('admin', 'web'));
        $owner = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => false]);
        \App\Support\PermissionCatalog::syncToDatabase();
        $role = Role::findOrCreate('SiteFollowUpReader', 'web');
        $role->givePermissionTo(\Spatie\Permission\Models\Permission::where('key', 'page.dashboard')->firstOrFail());
        $owner->assignRole($role);
        $seller = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => true]);
        $customer = Customer::factory()->create();
        $customer->assignment()->create(['seller_id' => $manager->id]);
        $this->site->update(['is_active' => false, 'can_access_erp' => false]);
        $old = $this->invoice('03147', 100, $this->site, $customer);
        $invoice = $this->invoice('03148', 101, $this->site, $customer);
        config(['services.site_orders.responsible_user_id' => $owner->id]);
        SiteInvoiceResponsibility::assignDefault($invoice);
        $this->assertSame($owner->id, $invoice->siteResponsibleId());
        $this->assertNull($invoice->commissionSellerId());
        $this->assertNull($old->siteResponsibleId());
        $this->actingAs($owner)->get(route('dashboard'))->assertOk()->assertSee('۰۳۱۴۸')->assertDontSee('۰۳۱۴۷');
        $path = '/commercial/transfers/search?kind=invoice&from_id=';
        $this->getJson($path.$owner->id)->assertForbidden();
        $this->actingAs($manager)->get(route('dashboard'))->assertOk()->assertDontSee('سفارش‌های سایت با مسئولیت من');
        $this->getJson($path.$this->site->id.'&q=03148')->assertOk()->assertJsonCount(0, 'data');
        $item = $this->getJson($path.$owner->id.'&q=۰۳۱۴۸')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.site_responsible', true)->json('data.0');
        $this->assertStringContainsString(SiteInvoiceSeller::LABEL, $item['detail']);
        $payload = ['submission_key' => (string) Str::uuid(), 'kind' => 'invoice', 'from_id' => $owner->id,
            'to_id' => $seller->id, 'reason' => 'انتقال سفارش سایت', 'action' => 'register',
            'items' => [['id' => $invoice->id, 'token' => $item['token']]]];
        $this->postJson('/commercial/transfers', array_replace($payload, ['from_id' => $this->site->id]))->assertStatus(409);
        $this->postJson('/commercial/transfers', array_replace($payload, ['to_id' => $manager->id]))->assertUnprocessable();
        $doc = $this->postJson('/commercial/transfers', array_replace($payload, ['action' => 'draft']))->assertCreated()->json();
        $this->assertSame($owner->id, $invoice->fresh()->siteResponsibleId());
        $this->postJson('/commercial/transfers/'.$doc['id'].'/register', ['version' => 1])->assertOk();
        $this->postJson('/commercial/transfers', array_replace($payload, ['submission_key' => (string) Str::uuid()]))->assertStatus(409);
        $assigned = $invoice->fresh();
        $this->assertSame($seller->name, $assigned->sellerDisplayName());
        $this->assertNull($assigned->siteResponsibleId());
        $this->assertSame($seller->id, $assigned->commissionSellerId());
        $this->getJson($path.$owner->id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path.$seller->id)->assertOk()->assertJsonPath('data.0.id', $invoice->id);
        $this->actingAs($owner)->get(route('dashboard'))->assertOk()->assertDontSee('سفارش‌های سایت با مسئولیت من');
        $this->actingAs($manager)->postJson('/commercial/transfers/'.$doc['id'].'/cancel', ['version' => 2, 'reason' => 'اصلاح سند'])->assertOk();
        $restored = $invoice->fresh();
        $this->assertSame($owner->id, $restored->siteResponsibleId());
        $this->assertSame(SiteInvoiceSeller::LABEL, $restored->sellerDisplayName());
        $this->assertSame($this->site->id, $restored->seller_id);
        $this->assertNull($restored->commissionSellerId());
        $this->assertSame($invoice->total, $restored->total);
        $this->assertSame($manager->id, $customer->assignment()->first()->seller_id);
        $this->assertFalse((bool) $owner->fresh()->is_seller);
        $this->assertDatabaseCount(SellerReassignmentAudit::class, 2);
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
