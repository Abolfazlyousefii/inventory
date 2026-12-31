<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ArchivedInvoicePresentationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Invoice $invoice;
    private InvoicePayment $payment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('customer_invoice_payment', [
            'name' => 'Archive Test Payee', 'national_id' => '1234567890',
            'iban' => 'IR123456789012345678901234', 'account' => '12345678', 'card' => '1234-5678-9012-3456',
        ]);
        PermissionCatalog::syncToDatabase();
        $this->admin = User::factory()->create(['name' => 'مدیر آزمون']);
        $this->admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($this->admin);

        $customer = Customer::factory()->create();
        $this->invoice = Invoice::create([
            'uuid' => '03712', 'customer_id' => $customer->id, 'customer_name' => 'مشتری بایگانی',
            'status' => Invoice::STATUS_SHIPPED, 'subtotal' => 100_000, 'total' => 100_000,
        ]);
        $category = Category::create(['name' => 'لوازم جانبی']);
        $product = Product::withoutEvents(fn () => Product::create([
            'category_id' => $category->id, 'name' => 'کابل بایگانی', 'sku' => 'ARCHIVE-CABLE',
            'stock' => 20, 'price' => 50_000, 'is_sellable' => true,
        ]));
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'variant_name' => 'مشکی', 'variant_code' => 'ARCHIVE-BLACK',
            'is_active' => true, 'sales_enabled' => true, 'stock' => 20, 'sell_price' => 50_000,
        ]);
        $this->invoice->items()->create([
            'product_id' => $product->id, 'variant_id' => $variant->id,
            'quantity' => 2, 'price' => 50_000, 'line_total' => 100_000,
        ]);
        $this->payment = $this->invoice->payments()->create([
            'customer_id' => $customer->id, 'created_by' => $this->admin->id,
            'method' => 'cash', 'amount' => 20_000, 'paid_at' => now(), 'note' => 'رسید پرداخت قبلی',
        ]);
        $this->invoice->notes()->create(['user_id' => $this->admin->id, 'body' => 'یادداشت تحویل بسته']);
        ActivityLog::create([
            'user_id' => $this->admin->id, 'subject_type' => Invoice::class, 'subject_id' => $this->invoice->id,
            'action' => 'invoice_checked', 'description' => 'کنترل مبلغ توسط مالی', 'occurred_at' => now(),
        ]);
    }

    private function markCancelled(): void
    {
        $this->invoice->update([
            'status' => Invoice::STATUS_NOT_SHIPPED, 'cancelled_by' => $this->admin->id, 'cancelled_at' => now(),
            'cancellation_reason' => 'انصراف خریدار', 'cancellation_note' => 'برگشت کامل بسته به انبار',
        ]);
        $this->invoice->histories()->create([
            'action_type' => 'status_changed', 'field_name' => 'status', 'done_by' => $this->admin->id,
            'old_value' => Invoice::STATUS_SHIPPED, 'new_value' => Invoice::STATUS_NOT_SHIPPED,
            'description' => 'ثبت بازگشت حواله توسط انبار', 'done_at' => now(),
        ]);
    }

    private function assertStandardPage(TestResponse $page): void
    {
        $page->assertOk()->assertViewIs('invoices.show')
            ->assertSee('فاکتور شماره '.$this->invoice->uuid)
            ->assertSee('مشتری بایگانی')->assertSee('کابل بایگانی')->assertSee('رسید پرداخت قبلی')
            ->assertSee('مشاهدهٔ سوابق')->assertSee('کنترل مبلغ توسط مالی')->assertSee('یادداشت تحویل بسته')
            ->assertSee('چاپ فاکتور')->assertSee(route('invoices.print', $this->invoice->uuid), false)
            ->assertDontSee('پرونده کامل فاکتور، اقلام، پرداخت‌ها، یادداشت‌ها و لاگ تغییرات کاربران')
            ->assertDontSee('class="hero-title', false);
    }

    public function test_legacy_link_opens_the_standard_active_invoice_without_the_archive_header(): void
    {
        $page = $this->followingRedirects()->get(route('archive.invoices.show', $this->invoice->uuid));
        $this->assertStandardPage($page);
        $page->assertDontSee('علت لغو')->assertSee(route('invoices.edit', $this->invoice->uuid), false);
        $this->get(route('invoices.print', $this->invoice->uuid))->assertOk()->assertDontSeeText('لغوشده')
            ->assertSeeText('مشخصات واریز')->assertDontSee('class="collection-checkbox"', false);
        $this->get(route('invoices.print', ['uuid' => $this->invoice->uuid, 'mode' => 'customer']))
            ->assertOk()->assertSeeText('مشخصات واریز')->assertSeeText('Archive Test Payee');
    }

    public function test_warehouse_print_contains_only_operational_details_and_persian_numbers(): void
    {
        $this->invoice->items->first()->variant->update(['variant_code' => 'WH-0512', 'variant_name' => 'مشکی A15']);
        foreach ([
            route('vouchers.sales.print', $this->invoice->uuid),
            route('invoices.print', ['uuid' => $this->invoice->uuid, 'mode' => 'warehouse']),
        ] as $url) {
            $this->get($url)->assertOk()->assertSeeText('برگه جمع‌آوری و تحویل')
                ->assertSeeText('۰۳۷۱۲')->assertSeeText('کابل بایگانی')->assertSeeText('مشکی A۱۵')
                ->assertSeeText('WH-۰۵۱۲')->assertSeeText('کنترل انبار')->assertSeeText('تحویل‌گیرنده')
                ->assertDontSeeText('قیمت واحد')->assertDontSeeText('ریال')->assertDontSeeText('تخفیف')
                ->assertDontSeeText('Archive Test Payee')->assertDontSeeText('مشخصات واریز')
                ->assertDontSeeText('رسید پرداخت قبلی')->assertDontSeeText('۱۰۰٬۰۰۰');
        }
    }

    public function test_collection_permission_alone_cannot_switch_the_warehouse_link_to_a_financial_copy(): void
    {
        $picker = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $picker->assignRole(Role::findOrCreate('warehouse', 'web'));
        $picker->permissions()->attach(AccessPermission::where('key', 'page.warehouse.collection')->sole()->id);
        $this->actingAs($picker)->get(route('vouchers.sales.show', $this->invoice->uuid))
            ->assertOk()->assertDontSeeText('چاپ نسخه مشتری')->assertSee(route('vouchers.sales.print', $this->invoice->uuid));
        $this->get(route('vouchers.sales.print', ['uuid' => $this->invoice->uuid, 'mode' => 'customer']))
            ->assertOk()->assertSeeText('برگه جمع‌آوری و تحویل')->assertDontSeeText('ریال')->assertDontSeeText('Archive Test Payee')
            ->assertDontSee('mode=customer');
        $this->get(route('invoices.print', $this->invoice->uuid))->assertForbidden();
    }

    public function test_cancelled_detail_preserves_history_and_payment_but_offers_no_document_mutations(): void
    {
        $this->markCancelled();
        foreach (['archive.invoices.show', 'invoices.show'] as $name) {
            $page = $this->followingRedirects()->get(route($name, $this->invoice->uuid));
            $this->assertStandardPage($page);
            $page->assertSeeText('لغوشده')->assertSee('علت لغو')
                ->assertSee('انصراف خریدار')->assertSee('برگشت کامل بسته به انبار')
                ->assertSee('ثبت بازگشت حواله توسط انبار')->assertSee(route('invoices.cancelled'), false)
                ->assertDontSee('showPaymentModal', false)->assertDontSee('cancelReapprovalInvoiceModal', false)
                ->assertDontSee(route('account-statements.payments.edit', [$this->invoice->customer_id, $this->payment->id]), false);
            foreach (['invoices.edit', 'invoices.cancel', 'invoices.payments.store', 'finance.invoices.reapprove'] as $action) {
                $page->assertDontSee(route($action, $this->invoice->uuid), false);
            }
        }
        $this->assertSame(Invoice::STATUS_NOT_SHIPPED, $this->invoice->fresh()->status);
        $this->assertSame(20_000, (int) $this->payment->fresh()->amount);
    }

    public function test_cancelled_list_links_to_the_standard_page_and_print_and_preserves_return_filters(): void
    {
        $this->markCancelled();
        $filters = ['q' => $this->invoice->uuid, 'page' => '1'];
        $list = route('invoices.cancelled', $filters);
        $show = route('invoices.show', ['uuid' => $this->invoice->uuid] + $filters);
        $this->get($list)->assertOk()
            ->assertSee('href="'.e($show).'"', false)
            ->assertSee('href="'.route('invoices.print', $this->invoice->uuid).'"', false)
            ->assertDontSee(route('archive.invoices.show', $this->invoice->uuid), false);
        $this->get($show)->assertOk()->assertSee('href="'.e($list).'"', false);
    }

    public function test_invoice_only_seller_cannot_open_the_archive_print_or_see_internal_warehouse_history(): void
    {
        $seller = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => true]);
        $seller->permissions()->attach(AccessPermission::where('key', 'invoices.show')->sole()->id);
        $this->invoice->update(['seller_id' => $seller->id]);
        $this->markCancelled();

        $this->actingAs($seller)->get(route('invoices.show', $this->invoice->uuid))
            ->assertOk()->assertViewIs('invoices.show')->assertSee('کابل بایگانی')
            ->assertDontSee('ثبت بازگشت حواله توسط انبار')->assertDontSee('علت لغو')
            ->assertDontSee(route('invoices.print', $this->invoice->uuid), false)
            ->assertDontSee(route('invoices.cancelled'), false);
        $this->get(route('invoices.print', $this->invoice->uuid))->assertForbidden();
        $this->get(route('archive.invoices.show', $this->invoice->uuid))->assertForbidden();
        $this->get(route('invoices.cancelled'))->assertForbidden();
    }

    public function test_cancelled_print_is_marked_on_both_copies_including_legacy_print_links(): void
    {
        $this->markCancelled();
        foreach ([
            ['invoices.print', [], 'warehouse'],
            ['invoices.print', ['mode' => 'customer'], 'customer'],
            ['archive.invoices.show', ['print' => 'customer'], 'customer'],
            ['archive.invoices.show', ['mode' => 'warehouse'], 'warehouse'],
        ] as [$route, $query, $mode]) {
            $this->followingRedirects()->get(route($route, ['uuid' => $this->invoice->uuid] + $query))
                ->assertOk()->assertViewIs('prints.invoice')
                ->assertViewHas('printData', fn ($data) => $data['number'] === $this->invoice->uuid && $data['mode'] === $mode)
                ->assertSeeText('لغوشده')->assertSeeText('برای پرداخت یا تحویل کالا اعتبار ندارد')
                ->assertSeeText('کابل بایگانی')->assertDontSeeText('مشخصات واریز')
                ->assertDontSeeText('Archive Test Payee')->assertDontSeeText('مانده کل حساب مشتری')
                ->assertDontSeeText('کنترل انبار')->assertDontSee('class="collection-checkbox"', false);
        }
    }

    public function test_archive_detail_and_print_do_not_bypass_page_or_invoice_access(): void
    {
        $this->markCancelled();
        $unrelated = User::factory()->create(['is_active' => true, 'can_access_erp' => true]);
        $unrelated->permissions()->attach(AccessPermission::where('key', 'page.sales.invoices')->sole()->id);
        $this->actingAs($unrelated)->get(route('invoices.cancelled'))->assertOk()
            ->assertDontSee(route('invoices.show', $this->invoice->uuid), false)
            ->assertDontSee(route('invoices.print', $this->invoice->uuid), false);
        foreach ([$unrelated, User::factory()->create(['is_active' => true, 'can_access_erp' => true])] as $user) {
            $this->actingAs($user);
            foreach ([
                route('invoices.show', $this->invoice->uuid),
                route('archive.invoices.show', $this->invoice->uuid),
                route('invoices.print', $this->invoice->uuid),
                route('archive.invoices.show', ['uuid' => $this->invoice->uuid, 'print' => 'customer']),
                route('archive.invoices.show', ['uuid' => $this->invoice->uuid, 'mode' => 'warehouse']),
            ] as $url) {
                $this->followingRedirects()->get($url)->assertForbidden()->assertDontSee('مشتری بایگانی');
            }
        }
    }
}
