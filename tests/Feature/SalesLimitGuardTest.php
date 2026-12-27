<?php

namespace Tests\Feature;

use App\Models\{Customer, Invoice, PreinvoiceDraftReservation, PreinvoiceOrder, Product, ProductVariant, User, WarehouseSalesLimitRule, WarehouseStock};
use App\Services\WarehouseSalesLimits;
use App\Services\WarehouseStockService;
use App\Support\FinanceDocumentVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

class SalesLimitGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private Customer $customer;
    private array $rows;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(18, 0));
        $this->seller = $this->authorizedUser('page.sales.preinvoices');
        $this->actingAs($this->seller);
        $this->rows = largePayloadProducts(2);
    }

    private function authorizedUser(string $key): User
    {
        $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
        $permission->forceFill(['key' => $key])->save();
        $role = Role::findOrCreate('sales-limit-'.Str::random(8), 'web');
        $role->givePermissionTo($permission);
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => $key === 'page.sales.preinvoices']);
        $user->assignRole($role);
        if ($user->is_seller) {
            $this->customer = Customer::factory()->create();
            $this->customer->assignment()->create(['seller_id' => $user->id]);
        }

        return $user;
    }

    private function rule(array $options = [], bool $enabled = true): WarehouseSalesLimitRule
    {
        $settings = $options + [
            'level' => 'variant', 'target_id' => $this->rows[0]['variant_id'],
            'target_ids' => array_column($this->rows, 'variant_id'),
            'allocation' => 'each', 'mode' => 'count', 'fixed' => 5, 'percent_bps' => null, 'minimum' => 0,
            'scope' => 'seller', 'period' => 'range', 'date_from' => '2026-12-10', 'date_to' => '2026-12-20',
        ];
        $rule = app(WarehouseSalesLimits::class)->save($settings, (string) Str::uuid(), $this->seller->id);
        if ($enabled) {
            $rule->forceFill(['enabled_at' => now()])->save();
        }

        return $rule;
    }

    private function payload(int $quantity, int $index = 0): array
    {
        return $this->submission([['quantity' => $quantity] + $this->rows[$index]]);
    }

    private function submission(array $rows): array
    {
        return largePayloadPost($rows, ['customer_id' => $this->customer->id, 'customer_mobile' => $this->customer->mobile]);
    }

    private function freeStock(int $index = 0): int
    {
        return (int) WarehouseStock::where('product_variant_id', $this->rows[$index]['variant_id'])->value('quantity');
    }

    public function test_direct_submit_checks_cumulative_sales_across_midnight_and_retries_only_once(): void
    {
        $this->rule();
        $url = route('preinvoice.draft.save');
        $first = $this->payload(3);
        $this->post($url, $first)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $first)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, PreinvoiceOrder::count());
        $this->assertNotNull(PreinvoiceOrder::sole()->sales_limit_submitted_at);
        $this->travel(8)->hours();
        $this->post($url, $this->payload(2))->assertSessionHasNoErrors();
        $this->post($url, $this->payload(1) + ['limit' => 99999, 'enforced' => false])->assertSessionHasErrors('preinvoice');
        $this->assertSame(2, PreinvoiceOrder::count());
        $this->assertSame(995, $this->freeStock());
        $this->assertSame(5, (int) PreinvoiceDraftReservation::where('reservation_scope', 'official')->sum('quantity'));
        $this->actingAs($this->authorizedUser('page.sales.preinvoices'));
        $this->post($url, $this->payload(5))->assertSessionHasNoErrors();
        $this->assertSame(990, $this->freeStock());
    }

    public function test_failed_draft_submit_rolls_back_edited_quantities_status_and_inventory(): void
    {
        $this->rule();
        $draft = largePayloadOrder($this->seller, [$this->rows[0]]);
        $line = $draft->items->sole();
        $edited = ['item_id' => $line->id, 'quantity' => 6] + $this->rows[0];
        $url = route('preinvoice.draft.update', $draft->uuid);
        $this->put($url, $this->submission([$edited]))->assertSessionHasErrors('preinvoice');
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $draft->fresh()->status);
        $this->assertNull($draft->fresh()->sales_limit_submitted_at);
        $this->assertSame(2, (int) $line->fresh()->quantity);
        $this->assertSame(1000, $this->freeStock());
        $this->assertDatabaseCount('preinvoice_draft_reservations', 0);
        $edited['quantity'] = 5;
        $this->put($url, $this->submission([$edited]))->assertSessionHasNoErrors();
        $this->assertSame(PreinvoiceOrder::STATUS_PENDING_FINANCE, $draft->fresh()->status);
        $this->assertSame(995, $this->freeStock());
    }

    public function test_a_shared_limit_applies_across_products_and_cannot_be_bypassed_by_splitting_orders(): void
    {
        $this->rule(['allocation' => 'shared', 'scope' => 'company']);
        $url = route('preinvoice.draft.save');
        $this->post($url, $this->submission([['quantity' => 4] + $this->rows[0], $this->rows[1]]))->assertSessionHasErrors('preinvoice');
        $this->assertSame(0, PreinvoiceOrder::count());
        $this->post($url, $this->payload(3, 0))->assertSessionHasNoErrors();
        $this->actingAs($this->authorizedUser('page.sales.preinvoices'));
        $this->post($url, $this->payload(3, 1))->assertSessionHasErrors('preinvoice');
        $this->assertSame(1000, $this->freeStock(1));
        $this->post($url, $this->payload(2, 1))->assertSessionHasNoErrors();
        $this->assertSame(998, $this->freeStock(1));
    }

    public function test_daily_limit_error_explains_the_next_step_and_does_not_repeat_the_product_name(): void
    {
        $row = $this->rows[0];
        Product::query()->whereKey($row['product_id'])->update(['name' => 'PVD MAGSAFE']);
        ProductVariant::query()->whereKey($row['variant_id'])->update(['variant_name' => 'PVD MAGSAFE A17']);

        $this->rule(['scope' => 'customer', 'period' => 'day', 'mode' => 'percent', 'percent_bps' => 1000, 'fixed' => null]);

        $response = $this->post(route('preinvoice.draft.save'), $this->payload(101));
        $response->assertSessionHasErrors(['preinvoice', 'sales_limit']);

        $message = session('errors')->getBag('default')->first('preinvoice');
        $this->assertStringContainsString('برای ادامه', $message);
        $this->assertStringContainsString('مدیر فروش', $message);
        $this->assertStringContainsString('حداکثر به ۱۰۰ عدد', $message);
        $this->assertStringContainsString('PVD MAGSAFE · A17', $message);
        $this->assertStringNotContainsString('PVD MAGSAFE · PVD MAGSAFE A17', $message);
        $this->assertStringContainsString('این محدودیت جداگانه را تغییر نمی‌دهد', $message);
    }

    public function test_daily_percentage_uses_free_stock_and_resets_usage_at_midnight(): void
    {
        $this->rule(['scope' => 'customer', 'period' => 'day', 'mode' => 'percent', 'percent_bps' => 1000, 'fixed' => null]);
        $url = route('preinvoice.draft.save');
        $this->post($url, $this->payload(80))->assertSessionHasNoErrors();
        $this->post($url, $this->payload(13))->assertSessionHasErrors('preinvoice');
        $this->post($url, $this->payload(12))->assertSessionHasNoErrors();
        $this->post($url, $this->payload(1))->assertSessionHasErrors('preinvoice');
        $this->travel(8)->hours();
        $this->post($url, $this->payload(90))->assertSessionHasNoErrors();
        $this->assertSame(818, $this->freeStock());
        $this->assertSame(3, PreinvoiceOrder::count());
    }

    public function test_restock_and_stock_reduction_change_customer_caps_without_losing_usage(): void
    {
        $this->rule(['scope' => 'customer', 'mode' => 'percent', 'percent_bps' => 1000, 'fixed' => null]);
        $url = route('preinvoice.draft.save');
        $row = $this->rows[0];
        $central = WarehouseStockService::centralWarehouseId();
        $this->post($url, $this->payload(60))->assertSessionHasNoErrors();
        $this->assertSame(940, $this->freeStock());
        WarehouseStockService::set($central, $row['product_id'], $row['variant_id'], 2000);
        $this->post($url, $this->payload(141))->assertSessionHasErrors('preinvoice');
        $this->assertSame(2000, $this->freeStock());
        $this->post($url, $this->payload(140))->assertSessionHasNoErrors();
        $this->assertSame(1860, $this->freeStock());
        $this->customer = Customer::factory()->create();
        $this->customer->assignment()->create(['seller_id' => $this->seller->id]);
        $this->post($url, $this->payload(187))->assertSessionHasErrors('preinvoice');
        $this->post($url, $this->payload(170))->assertSessionHasNoErrors();
        WarehouseStockService::set($central, $row['product_id'], $row['variant_id'], 1500);
        $this->post($url, $this->payload(1))->assertSessionHasErrors('preinvoice');
        $this->assertSame(1500, $this->freeStock());
        $this->assertSame(3, PreinvoiceOrder::count());
    }

    public function test_a_drafts_own_hold_does_not_shrink_its_live_limit_or_get_released_on_failure(): void
    {
        $this->rule(['mode' => 'percent', 'percent_bps' => 1000, 'fixed' => null]);
        $payload = $this->payload(100);
        $this->post(route('preinvoice.draft.save'), ['intent' => 'draft'] + $payload)->assertSessionHasNoErrors();
        $draft = PreinvoiceOrder::sole();
        $this->assertSame(900, $this->freeStock());
        $url = route('preinvoice.draft.update', $draft->uuid);
        $this->put($url, ['reservation_token' => $payload['reservation_token']] + $this->payload(101))->assertSessionHasErrors('preinvoice');
        $this->assertSame(900, $this->freeStock());
        $this->assertSame(100, (int) PreinvoiceDraftReservation::whereNull('released_at')->sum('quantity'));
        $this->put($url, $payload)->assertSessionHasNoErrors();
        $this->assertSame(900, $this->freeStock());
        $this->assertSame(100, (int) PreinvoiceDraftReservation::where('reservation_scope', 'official')->sum('quantity'));
        $this->assertSame(PreinvoiceOrder::STATUS_PENDING_FINANCE, $draft->fresh()->status);
    }

    public function test_shared_percentage_includes_live_stock_and_usage_of_other_selected_products(): void
    {
        $this->rule(['scope' => 'company', 'allocation' => 'shared', 'mode' => 'percent', 'percent_bps' => 1000, 'fixed' => null]);
        $url = route('preinvoice.draft.save');
        $this->post($url, $this->payload(120))->assertSessionHasNoErrors();
        $row = $this->rows[1];
        WarehouseStockService::set(WarehouseStockService::centralWarehouseId(), $row['product_id'], $row['variant_id'], 2000);
        // 10% of the current 880 + 2000, less 120 already committed.
        $this->post($url, $this->payload(169, 1))->assertSessionHasErrors('preinvoice');
        $this->post($url, $this->payload(168, 1))->assertSessionHasNoErrors();
        $this->assertSame(880, $this->freeStock());
        $this->assertSame(1832, $this->freeStock(1));
    }

    public function test_document_limit_preserves_drafts_and_applies_to_each_submitted_document_separately(): void
    {
        $this->rule(['scope' => 'document', 'period' => 'day']);
        $url = route('preinvoice.draft.save');
        $this->post($url, ['intent' => 'draft'] + $this->payload(7))->assertSessionHasNoErrors();
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, PreinvoiceOrder::sole()->status);
        $this->assertNull(PreinvoiceOrder::sole()->sales_limit_submitted_at);
        $this->assertSame(993, $this->freeStock());
        $this->post($url, $this->payload(6))->assertSessionHasErrors('preinvoice');
        $this->post($url, $this->payload(5))->assertSessionHasNoErrors();
        $this->post($url, $this->payload(5))->assertSessionHasNoErrors();
        $this->assertSame(983, $this->freeStock());
    }

    public function test_multiple_active_limits_include_earlier_sales_and_respect_the_strictest_remaining_cap(): void
    {
        $url = route('preinvoice.draft.save');
        $this->post($url, $this->payload(3))->assertSessionHasNoErrors();
        $this->rule(['scope'=>'seller', 'fixed'=>10]);
        $this->rule(['scope'=>'customer', 'fixed'=>6, 'minimum'=>2]);
        $this->post($url, $this->payload(1))->assertSessionHasErrors('preinvoice');
        $this->post($url, $this->payload(4))->assertSessionHasErrors('preinvoice');
        $this->post($url, $this->payload(3))->assertSessionHasNoErrors();
        $this->assertSame(994, $this->freeStock());
        $this->assertSame(2, PreinvoiceOrder::count());
    }

    public function test_inactive_archived_and_out_of_period_rules_do_not_block_submissions(): void
    {
        $this->rule([], false);
        $this->rule()->forceFill(['archived_at' => now()])->save();
        $this->rule(['date_to' => '2026-12-14']);
        $this->rule(['date_from' => '2026-12-16']);
        $this->post(route('preinvoice.draft.save'), $this->payload(6))->assertSessionHasNoErrors();
        $this->assertSame(994, $this->freeStock());
    }

    public function test_finance_cannot_increase_the_sales_quantity_or_replace_the_reservation(): void
    {
        $this->rule();
        $this->post(route('preinvoice.draft.save'), $this->payload(5))->assertSessionHasNoErrors();
        $order = PreinvoiceOrder::with('items')->sole();
        $item = $order->items->sole();
        $this->actingAs($this->authorizedUser('page.sales.preinvoice_finance_review'));
        $this->put(route('preinvoice.draft.finance.update', $order->uuid), [
            'intent' => 'save', 'action' => 'save', 'finance_version' => FinanceDocumentVersion::token($order),
            'items' => [['id' => $item->id, 'quantity' => 6, 'price' => $item->price]],
            'product_discounts' => [], 'invoice_discount_type' => 'none', 'invoice_discount_value' => '0',
            'edit_reason' => 'بررسی افزایش تعداد خارج از سقف فروش',
        ])->assertSessionHasErrors('items');
        $this->assertSame(5, (int) $item->fresh()->quantity);
        $this->assertSame(995, $this->freeStock());
        $this->assertSame(5, (int) PreinvoiceDraftReservation::where('reservation_scope', 'official')->sum('quantity'));
        $this->assertSame(0, Invoice::count());
    }
}
