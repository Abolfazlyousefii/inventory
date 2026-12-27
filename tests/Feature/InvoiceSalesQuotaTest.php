<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, Customer, Invoice, PreinvoiceDraftReservation, PreinvoiceOrder, User, Warehouse, WarehouseSalesLimitRule};
use App\Services\{InvoiceSalesCorrectionService, SalesHavalehService, WarehouseCollectionService, WarehouseStockService, WeeklySalesQuotaPeriod};
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once getcwd().'/tests/Support/LargePayloadFixtures.php';

final class InvoiceSalesQuotaTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private Customer $customer;
    private int $central;
    private array $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(16, 0));
        Http::fake();
        config(['services.request_driven_site_stock' => false]);
        $this->seller = User::factory()->create(['is_active'=>true, 'is_seller'=>true, 'can_access_erp'=>true]);
        $this->actingAs($this->seller);
        $this->customer = Customer::factory()->create();
        $this->customer->assignment()->create(['seller_id'=>$this->seller->id]);
        $this->central = WarehouseStockService::centralWarehouseId();
        $this->line = largePayloadProducts(1)[0];
        $this->stock(100);
        WarehouseSalesLimitRule::create([
            'request_key'=>(string) Str::uuid(), 'target_name'=>'Weekly test',
            'settings'=>[
                'level'=>WeeklySalesQuotaPeriod::LEVEL, 'scope'=>'customer', 'period'=>'week',
                'allocation'=>'each', 'mode'=>'percent', 'percent_bps'=>3000, 'minimum'=>0,
                'stock_basis'=>'weekly_snapshot', 'start_mode'=>'now', 'weekly_starts_at'=>now()->toDateTimeString(),
                'override_enabled'=>true, 'override_percent_bps'=>5000,
            ],
            'snapshot'=>[], 'version'=>1, 'enabled_at'=>now(),
            'created_by'=>$this->seller->id, 'updated_by'=>$this->seller->id,
        ]);
        app(WeeklySalesQuotaPeriod::class)->prepareActive();
    }

    private function stock(int $quantity, ?int $warehouse = null): void
    {
        WarehouseStockService::set($warehouse ?? $this->central, $this->line['id'], $this->line['variant_id'], $quantity);
    }

    private function free(?int $warehouse = null): int
    {
        return WarehouseStockService::available($warehouse ?? $this->central, $this->line['id'], $this->line['variant_id']);
    }

    private function issue(int $qty, ?int $source = null): Invoice
    {
        $order = largePayloadOrder($this->seller, [['quantity'=>$qty] + $this->line]);
        $order->forceFill([
            'customer_id'=>$this->customer->id, 'status'=>PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE,
            'sales_limit_submitted_at'=>now(),
        ])->save();
        $invoice = Invoice::create([
            'uuid'=>(string) Str::uuid(), 'preinvoice_order_id'=>$order->id, 'customer_id'=>$this->customer->id,
            'customer_name'=>$order->customer_name, 'customer_mobile'=>$order->customer_mobile,
            'status'=>Invoice::STATUS_COLLECTING, 'subtotal'=>$qty*$this->line['price'], 'total'=>$qty*$this->line['price'],
        ]);
        $invoice->items()->create(['quantity'=>$qty, 'source_warehouse_id'=>$source] + $this->line);
        $this->stock($this->free($source)-$qty, $source);
        return $invoice;
    }

    private function row(Invoice $invoice, int $qty): array
    {
        return ['id'=>$invoice->items()->sole()->id, 'quantity'=>$qty] + $this->line;
    }

    private function edit(Invoice $invoice, int $qty): Invoice
    {
        return app(WarehouseCollectionService::class)->updateInvoiceItemsInPlace(
            $invoice, [$this->row($invoice, $qty)], $this->seller, false, 'invoice_correction'
        );
    }

    private function denied(Invoice $invoice, callable $change, string $reason = 'APPROVAL_REQUIRED'): void
    {
        $old = $invoice->items()->sum('quantity');
        $stock = $this->free();
        try {
            $change();
            $this->fail('The increase exceeded the weekly quota.');
        } catch (ValidationException $error) {
            $this->assertSame('SALES_QUOTA_'.$reason, $error->errors()['sales_quota'][0] ?? $error->getMessage());
        }
        $this->assertSame($old, $invoice->items()->sum('quantity'));
        $this->assertSame($stock, $this->free());
        $this->assertSame($invoice->status, $invoice->fresh()->status);
    }

    public function test_owner_can_increase_to_normal_limit_without_double_counting_the_invoice(): void
    {
        $invoice = $this->issue(28);
        $invoice->update(['status'=>Invoice::STATUS_RETURNED_TO_SALES_AFTER_COLLECTION]);
        $service = app(InvoiceSalesCorrectionService::class);
        $result = $service->submit($invoice, $this->seller, [
            'opened_fingerprint'=>$service->fingerprint($invoice->fresh('items')), 'items'=>[$this->row($invoice, 30)],
            'invoice_discount_type'=>'amount', 'invoice_discount_value'=>0, 'change_note'=>'اصلاح تعداد',
        ]);
        $this->assertSame(30, (int) $result->items()->sum('quantity'));
        $this->assertSame(70, $this->free());
        $this->assertSame(Invoice::STATUS_PENDING_FINANCE_REAPPROVAL, $result->status);
    }

    public function test_sibling_invoice_counts_and_split_central_rows_cannot_bypass_exception_control(): void
    {
        $this->issue(19);
        $invoice = $this->issue(10, $this->central);
        $this->denied($invoice, fn () => app(WarehouseCollectionService::class)->updateCollectedItems(
            $invoice, [$this->row($invoice, 10), ['id'=>null, 'quantity'=>2]+$this->line], $this->seller
        ));
        $this->edit($invoice, 11);
        $this->assertSame(70, $this->free());
    }

    public function test_original_period_and_its_usage_are_preserved_after_rollover(): void
    {
        $this->issue(17);
        $invoice = $this->issue(12);
        $this->stock(300);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-19 00:00:02', 'Asia/Tehran'));
        app(WeeklySalesQuotaPeriod::class)->prepareActive();
        $this->denied($invoice, fn () => $this->edit($invoice, 14));
        $this->edit($invoice, 13);
        $this->assertSame('2026-12-15 16:00:00', $invoice->preinvoiceOrder()->first()->getRawOriginal('sales_limit_submitted_at'));
        $this->assertSame(299, $this->free());
    }

    public function test_before_first_activation_is_excluded(): void
    {
        $invoice = $this->issue(10);
        $invoice->preinvoiceOrder()->update(['sales_limit_submitted_at'=>now()->subSecond()]);
        $this->edit($invoice, 51);
        $this->assertSame(49, $this->free());
    }

    public function test_showroom_is_outside_quota(): void
    {
        $showroom = Warehouse::firstOrCreate(['type'=>'showroom'], ['name'=>'شوروم','is_active'=>true]);
        $this->stock(80, $showroom->id);
        $invoice = $this->issue(10, $showroom->id);
        $this->edit($invoice, 51);
        $this->assertSame(29, $this->free($showroom->id));
        $this->assertSame(100, $this->free());
    }

    public function test_external_order_is_excluded_even_when_invoice_has_no_external_id(): void
    {
        $invoice = $this->issue(10);
        $invoice->preinvoiceOrder()->update(['external_order_id'=>701]);
        $this->edit($invoice, 51);
        $this->assertSame(49, $this->free());
    }

    public function test_automatic_bundle_stays_outside_quota(): void
    {
        $invoice = $this->issue(10);
        DB::table('products')->where('id', $this->line['id'])->update(['is_bundle'=>true,'bundle_stock_mode'=>'automatic']);
        $this->edit($invoice, 51);
        $this->assertSame(49, $this->free());
    }

    public function test_legacy_havaleh_update_cannot_exceed_absolute_limit(): void
    {
        $this->seller->assignRole(Role::findOrCreate('warehouse', 'web'));
        PermissionCatalog::syncToDatabase();
        $this->seller->permissions()->syncWithoutDetaching(
            AccessPermission::whereIn('key', ['page.warehouse.issues', 'issues.edit'])->pluck('id')
        );
        $this->actingAs($this->seller->fresh());
        $invoice = $this->issue(29);
        $this->putJson(route('sales-havaleh.update', $invoice), ['items'=>[$this->row($invoice, 51)]])
            ->assertUnprocessable()->assertJsonPath('errors.sales_quota.0', 'SALES_QUOTA_ABSOLUTE_LIMIT');
        $this->assertSame(29, (int) $invoice->items()->sum('quantity'));
        $this->assertSame(71, $this->free());
    }

    public function test_legacy_finance_edit_cannot_raise_quantity_without_a_new_exception(): void
    {
        $invoice = $this->issue(29);
        $this->denied($invoice, fn () => app(SalesHavalehService::class)->updateInvoiceByFinance(
            $invoice, [], [$this->row($invoice, 31)], $this->seller->id, 'اصلاح تعداد'
        ));
    }

    public function test_failed_snapshot_prevents_only_an_increase(): void
    {
        $invoice = $this->issue(28);
        DB::table('warehouse_sales_limit_periods')->update(['status'=>'failed']);
        try {
            $this->edit($invoice, 29);
            $this->fail('A failed period must prevent a covered increase.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('preinvoice', $error->errors());
        }
        $this->assertSame(72, $this->free());
        $this->edit($invoice, 27);
        $this->assertSame(27, (int) $invoice->items()->sum('quantity'));
    }

    public function test_an_increase_needs_only_the_additional_stock(): void
    {
        $invoice = $this->issue(28);
        $this->stock(2);
        $this->edit($invoice, 30);
        $this->assertSame(0, $this->free());
    }

    public function test_legacy_reservation_before_activation_precedes_invoice_date(): void
    {
        $invoice = $this->issue(10);
        $invoice->preinvoiceOrder()->update(['sales_limit_submitted_at'=>null]);
        $hold = PreinvoiceDraftReservation::create([
            'token'=>(string) Str::uuid(), 'user_id'=>$this->seller->id, 'preinvoice_order_id'=>$invoice->preinvoice_order_id,
            'product_id'=>$this->line['id'], 'variant_id'=>$this->line['variant_id'], 'quantity'=>10,
            'reservation_scope'=>PreinvoiceDraftReservation::SCOPE_OFFICIAL, 'converted_at'=>now(),
        ]);
        $hold->forceFill(['created_at'=>now()->subMinute()])->save();
        $this->edit($invoice, 51);
        $this->assertSame(49, $this->free());
    }
}
