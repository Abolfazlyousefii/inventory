<?php

namespace Tests\Feature;

use App\Models\{AccessPermission, Customer, PreinvoiceOrder, User, WarehouseSalesLimitRule};
use App\Services\SalesActivity\Access;
use App\Services\{PreinvoiceDraftReservationService, SalesQuotaAccess, SalesWorkflowItems, WarehouseSalesLimits, WarehouseStockService, WeeklySalesQuotaPeriod};
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class WeeklyQuotaLiveStockTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private User $manager;
    private Customer $customer;
    private array $line;
    private int $central;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(16, 0));
        Http::preventStrayRequests();
        config(['services.request_driven_site_stock' => false]);
        PermissionCatalog::syncToDatabase();
        $active = ['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null];
        $this->manager = User::factory()->create($active + ['phone' => '09121110001']);
        $this->manager->permissions()->attach(AccessPermission::whereIn('key', [
            SalesQuotaAccess::APPROVE_PERMISSION, Access::VIEW,
        ])->pluck('id'));
        config(['sales-quota.all_sellers_approver_id' => $this->manager->id,
            'sales-quota.all_sellers_approver_phone' => $this->manager->phone]);
        $this->seller = User::factory()->create($active + ['is_seller' => true]);
        $this->seller->permissions()->attach(AccessPermission::where('key', 'page.sales.preinvoices')->firstOrFail()->id);
        $this->actingAs($this->seller);
        $this->customer = Customer::factory()->create();
        $this->customer->assignment()->create(['seller_id' => $this->seller->id]);
        $this->central = WarehouseStockService::centralWarehouseId();
        $this->line = largePayloadProducts(1)[0];
        $this->stock(10);
        WarehouseSalesLimitRule::create([
            'request_key' => (string) Str::uuid(), 'target_name' => 'Weekly customer quota',
            'settings' => [
                'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                'stock_basis' => 'weekly_snapshot', 'start_mode' => 'now', 'weekly_starts_at' => now()->toDateTimeString(),
                'override_enabled' => true, 'override_percent_bps' => 5000, 'override_approver_user_id' => $this->manager->id,
            ],
            'snapshot' => [], 'version' => 1, 'enabled_at' => now(),
            'created_by' => $this->manager->id, 'updated_by' => $this->manager->id,
        ]);
        app(WeeklySalesQuotaPeriod::class)->prepareActive();
    }

    private function stock(int $quantity): void
    {
        WarehouseStockService::set($this->central, $this->line['id'], $this->line['variant_id'], $quantity);
    }

    private function free(): int
    {
        return WarehouseStockService::available($this->central, $this->line['id'], $this->line['variant_id']);
    }

    private function draft(int $quantity): PreinvoiceOrder
    {
        $order = largePayloadOrder($this->seller, [['quantity' => $quantity] + $this->line]);
        $order->forceFill([
            'uuid' => (string) (31000 + $order->id), 'draft_token' => (string) Str::uuid(),
            'customer_id' => $this->customer->id, 'seller_id' => null,
        ])->save();
        return $order;
    }

    private function preview(PreinvoiceOrder $order): TestResponse
    {
        return $this->postJson(route('preinvoice.quota-requests.preview'), ['draft_uuid' => $order->uuid])->assertOk();
    }

    private function holdOne(PreinvoiceOrder $order): void
    {
        app(PreinvoiceDraftReservationService::class)->syncReservationRows(
            $order->draft_token, $this->seller->id, [['quantity' => 1] + $this->line], false, $order->uuid
        );
        $this->assertSame(4, $this->free());
    }

    private function submit(PreinvoiceOrder $order): TestResponse
    {
        $item = $order->items->sole();
        $payload = largePayloadPost([['item_id' => $item->id, 'quantity' => $item->quantity] + $this->line], [
            'reservation_token' => $order->draft_token,
            'customer_id' => $this->customer->id, 'customer_mobile' => $this->customer->mobile,
        ]);
        return $this->put(route('preinvoice.draft.update', $order->uuid), $payload);
    }

    public function test_live_stock_allows_the_last_units_even_after_the_customer_exceeds_the_weekly_cap(): void
    {
        $this->submit($this->draft(3))->assertSessionHasNoErrors();
        $this->stock(4);
        $first = $this->draft(3);
        $this->preview($first)->assertJsonPath('status', 'normal');
        $this->submit($first)->assertSessionHasNoErrors()->assertRedirect(route('preinvoice.my.show', $first->uuid));
        $this->assertSame(1, $this->free());

        $last = $this->draft(1);
        $this->preview($last)->assertJsonPath('status', 'normal');
        $this->submit($last)->assertSessionHasNoErrors()->assertRedirect(route('preinvoice.my.show', $last->uuid));
        $this->assertSame(0, $this->free());
        $this->assertDatabaseCount('warehouse_sales_limit_approvals', 0);

        $next = $this->draft(1);
        $this->preview($next)->assertJsonPath('status', 'blocked')->assertJsonPath('items.0.result', 'stock');
        $this->stock(5);
        $this->preview($next)->assertJsonPath('status', 'blocked')->assertJsonPath('items.0.used', 7)
            ->assertJsonPath('items.0.result', 'absolute_limit');
        $this->submit($next)->assertSessionHasErrors(['sales_quota' => 'SALES_QUOTA_ABSOLUTE_LIMIT']);
        $this->assertSame(5, $this->free());
    }

    public static function aboveNormalLimit(): array
    {
        return [
            '40 percent' => [1, 'approval_required', 'approval_required'],
            '50 percent' => [2, 'approval_required', 'approval_required'],
            '60 percent' => [3, 'blocked', 'absolute_limit'],
        ];
    }

    #[DataProvider('aboveNormalLimit')]
    public function test_own_draft_hold_cannot_turn_five_available_units_into_four(int $quantity, string $status, string $reason): void
    {
        $this->submit($this->draft(3))->assertSessionHasNoErrors();
        $this->stock(5);
        $order = $this->draft($quantity);
        $this->holdOne($order);
        $this->preview($order)->assertJsonPath('status', $status)->assertJsonPath('items.0.result', $reason)
            ->assertJsonPath('items.0.used', 3)->assertJsonPath('items.0.available_stock', 5)
            ->assertJsonPath('items.0.normal_cap', 3)->assertJsonPath('items.0.absolute_cap', 5);
        $this->submit($order)->assertSessionHasErrors(['sales_quota' => 'SALES_QUOTA_'.strtoupper($reason)]);
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $order->fresh()->status);
        $this->assertSame(4, $this->free());
    }

    public function test_other_draft_stock_stays_reserved_and_low_stock_cannot_be_oversold(): void
    {
        $this->stock(5);
        $other = $this->draft(1);
        $this->holdOne($other);
        $tooMany = $this->draft(5);
        $this->preview($tooMany)->assertJsonPath('status', 'blocked')->assertJsonPath('items.0.result', 'stock')
            ->assertJsonPath('items.0.available_stock', 4);
        $this->submit($tooMany)->assertSessionHasErrors(['sales_quota' => 'SALES_QUOTA_STOCK']);
        $this->assertSame(4, $this->free());

        $remaining = $this->draft(4);
        $this->preview($remaining)->assertJsonPath('status', 'normal');
        $this->submit($remaining)->assertSessionHasNoErrors()->assertRedirect(route('preinvoice.my.show', $remaining->uuid));
        $this->assertSame(0, $this->free());
        $this->assertDatabaseHas('preinvoice_draft_reservations', [
            'token' => $other->draft_token, 'released_at' => null, 'quantity' => 1,
        ]);
    }

    public function test_five_sellable_units_require_both_reviews_above_half_but_four_are_exempt(): void
    {
        $executive = User::factory()->create([
            'is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null, 'phone' => '09121110002',
        ]);
        $executive->permissions()->attach(AccessPermission::where('key', Access::VIEW)->firstOrFail()->id);
        config(['sales-quota.executive_user_id' => $executive->id]);
        $this->submit($this->draft(3))->assertSessionHasNoErrors();
        $this->stock(5);

        $order = $this->draft(4);
        $this->preview($order)->assertJsonPath('status', 'approval_required')
            ->assertJsonPath('requires_executive', true)->assertJsonPath('items.0.used', 3)
            ->assertJsonPath('items.0.available_stock', 5)->assertJsonPath('items.0.result', 'absolute_limit');
        $this->submit($order)->assertSessionHasErrors(['sales_quota' => 'SALES_QUOTA_APPROVAL_REQUIRED']);
        $this->assertSame(5, $this->free());

        $this->stock(4);
        $this->preview($order)->assertJsonPath('status', 'normal');
        $this->submit($order)->assertSessionHasNoErrors();
        $this->assertSame(0, $this->free());
    }

    public function test_low_stock_does_not_remove_an_independent_daily_limit(): void
    {
        $this->stock(4);
        $daily = app(WarehouseSalesLimits::class)->save([
            'level' => 'variant', 'target_id' => $this->line['variant_id'], 'target_ids' => [$this->line['variant_id']],
            'allocation' => 'each', 'mode' => 'count', 'fixed' => 3, 'percent_bps' => null, 'minimum' => 0,
            'scope' => 'customer', 'period' => 'day',
        ], (string) Str::uuid(), $this->manager->id);
        $daily->forceFill(['enabled_at' => now()])->save();
        $order = $this->draft(4);
        $this->submit($order)->assertSessionHasErrors(['sales_limit' => 'SALES_LIMIT_DAILY_OR_RANGE']);
        $this->assertSame(PreinvoiceOrder::STATUS_DRAFT, $order->fresh()->status);
        $this->assertSame(4, $this->free());
    }

    public function test_manager_rechecks_the_official_hold_with_live_stock_before_increasing_a_line(): void
    {
        $order = $this->draft(2);
        $this->submit($order)->assertSessionHasNoErrors();
        config(['sales_workflow.enabled' => true]);
        $order->refresh()->forceFill(['sales_stage' => 'manager'])->save();
        $this->actingAs($this->manager);
        $item = $order->items->sole();
        $proposed = [$item->id => 4];
        $workflow = app(SalesWorkflowItems::class);
        $this->stock(2);
        $this->assertNull($workflow->limits($order)[$item->id]['quota']);
        $workflow->previewIncreases($order, $proposed);

        // A receipt between preview and save brings the pre-order quantity back to five.
        $this->stock(3);
        $this->assertSame(2, $workflow->limits($order)[$item->id]['quota']);
        foreach ([
            fn () => $workflow->previewIncreases($order, $proposed),
            fn () => $workflow->sync($order, $proposed, $this->manager),
        ] as $increase) {
            try {
                $increase();
                $this->fail('The two units already reserved must count toward the threshold.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('items', $error->errors());
            }
        }
        $this->assertSame(3, $this->free());
        $this->assertSame(2, (int) $item->fresh()->quantity);

        $this->stock(2);
        $updated = $workflow->sync($order, $proposed, $this->manager);
        $this->assertSame(4, (int) $updated->items()->sole()->quantity);
        $this->assertSame(0, $this->free());
    }
}
