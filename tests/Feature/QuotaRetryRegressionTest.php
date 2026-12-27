<?php

namespace Tests\Feature;

use App\Http\Middleware\ProtectSalesCsrf;
use App\Models\{AccessPermission, Customer, PreinvoiceOrder, User, WarehouseSalesLimitRule, WarehouseStock};
use App\Services\SalesActivity\Access;
use App\Services\{SalesQuotaAccess, SalesQuotaApprovalService, WarehouseStockService, WeeklySalesQuotaPeriod};
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once getcwd().'/tests/Support/LargePayloadFixtures.php';

class QuotaRetryRegressionTest extends TestCase
{
    use RefreshDatabase;

    public static function retries(): array
    {
        return [
            'same form with refreshed CSRF' => ['same'],
            'different quantity and same token' => ['quantity'],
            'different reservation token' => ['token'],
            'missing reservation token' => ['missing'],
            'different authorized seller' => ['actor'],
            'draft edit after submission' => ['edit'],
            'expired official hold before cleanup' => ['expired'],
        ];
    }

    #[DataProvider('retries')]
    public function test_completed_draft_retry_does_not_repeat_the_sale(string $case): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(16, 0));
        config([
            'services.request_driven_site_stock' => false,
            'sms.default' => 'melipayamak', 'services.melipayamak.token' => 'test-only-fake-token',
            'services.melipayamak.body_id' => '901', 'sales-approval.sms_pattern' => '902',
            'sales-quota.request_pattern' => '903', 'sales-quota.otp_pattern' => '904', 'sales-quota.result_pattern' => '905',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://console.melipayamak.com/*' => Http::response(['recId' => 1])]);
        PermissionCatalog::syncToDatabase();
        $active = ['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null];
        $manager = User::factory()->create($active + ['phone' => '09121110001']);
        $manager->permissions()->attach(AccessPermission::whereIn('key', [SalesQuotaAccess::APPROVE_PERMISSION, Access::VIEW])->pluck('id')->all());
        config(['sales-quota.all_sellers_approver_id' => (string) $manager->id, 'sales-quota.all_sellers_approver_phone' => $manager->phone]);
        $seller = User::factory()->create($active + ['phone' => '09121110002']);
        $permission = AccessPermission::where('key', 'page.sales.preinvoices')->firstOrFail()->id;
        $seller->permissions()->attach($permission);
        $customer = Customer::factory()->create();
        $customer->assignment()->create(['seller_id' => $seller->id]);
        $row = ['quantity' => 98] + largePayloadProducts(1)[0];
        WarehouseStockService::set(WarehouseStockService::centralWarehouseId(), $row['id'], $row['variety_id'], 198);
        $order = largePayloadOrder($seller, [$row]);
        $order->forceFill(['uuid' => '03101', 'customer_id' => $customer->id, 'seller_id' => null])->save();
        WarehouseSalesLimitRule::create([
            'request_key' => (string) Str::uuid(), 'target_name' => 'Weekly test rule',
            'settings' => [
                'level' => WeeklySalesQuotaPeriod::LEVEL, 'scope' => 'customer', 'period' => 'week',
                'allocation' => 'each', 'mode' => 'percent', 'percent_bps' => 3000, 'minimum' => 0,
                'stock_basis' => 'weekly_snapshot', 'start_mode' => 'now', 'weekly_starts_at' => now()->toDateTimeString(),
                'override_enabled' => true, 'override_percent_bps' => 5000, 'override_approver_user_id' => $manager->id,
            ],
            'snapshot' => [], 'version' => 1, 'enabled_at' => now(), 'created_by' => $manager->id, 'updated_by' => $manager->id,
        ]);
        app(WeeklySalesQuotaPeriod::class)->prepareActive();
        $quota = app(SalesQuotaApprovalService::class);
        $this->actingAs($seller);
        $approval = $quota->request($seller, $order->uuid, 'Weekly exception', (string) Str::uuid());
        $this->actingAs($manager);
        $quota->sendOtp($manager, $approval->uuid, 'manager-test-session', 1);
        $quota->approve($manager, $approval->uuid, Http::recorded()->sole()[0]['args'][1], 'manager-test-session', 1);

        // Require valid CSRF for each request while allowing the session token to rotate.
        $this->app->bind(ProtectSalesCsrf::class, fn () => new class(app(), app('encrypter')) extends ProtectSalesCsrf {
            protected function runningUnitTests() { return false; }
        });
        $url = route('preinvoice.draft.update', $order->uuid);
        $line = ['item_id' => $order->items()->sole()->id] + $row;
        $fields = ['customer_id' => $customer->id, 'customer_mobile' => $customer->mobile];
        $payload = largePayloadPost([$line], $fields);
        $this->actingAs($seller)->withSession(['_token' => 'first-token']);
        $first = $this->put($url, ['_token' => 'first-token'] + $payload)
            ->assertRedirect(route('preinvoice.my.show', $order->uuid))->assertSessionHasNoErrors();
        $hold = DB::table('preinvoice_draft_reservations')->where('reservation_scope', 'official')->sole();
        $this->assertSame('consumed', $approval->refresh()->status);
        $this->travel(1)->minute();

        if ($case === 'actor') {
            $other = User::factory()->create($active);
            $other->permissions()->attach($permission);
            $this->actingAs($other);
        }
        if ($case === 'quantity') {
            $payload = largePayloadPost([['quantity' => 97] + $line], $fields + ['reservation_token' => $payload['reservation_token']]);
        }
        if ($case === 'token') $payload['reservation_token'] = (string) Str::uuid();
        if ($case === 'edit') $payload['intent'] = 'draft';
        if ($case === 'expired') $this->travelTo($order->fresh()->stock_frozen_until->copy()->addSecond());
        if ($case === 'missing') unset($payload['reservation_token']);
        $this->withSession(['_token' => 'refreshed-token']);
        if ($case === 'same') $this->put($url, ['_token' => 'first-token'] + $payload)->assertStatus(419);
        $retry = $this->put($url, ['_token' => 'refreshed-token'] + $payload);
        if ($case === 'same') {
            $retry->assertStatus($first->status())->assertRedirect($first->headers->get('Location'))
                ->assertSessionHasNoErrors()->assertSessionHas('preinvoice_submit_succeeded', true);
        } else {
            $retry->assertForbidden();
        }

        $this->assertSame(PreinvoiceOrder::STATUS_PENDING_FINANCE, PreinvoiceOrder::sole()->status);
        $this->assertSame(98, (int) $order->items()->sole()->quantity);
        $this->assertSame(100, (int) WarehouseStock::where('product_variant_id', $row['variety_id'])->sole()->quantity);
        $this->assertSame(98, (int) $hold->quantity);
        $this->assertNull($hold->released_at);
        $this->assertEquals($hold, DB::table('preinvoice_draft_reservations')->where('reservation_scope', 'official')->sole());
        $this->assertDatabaseHas('warehouse_sales_limit_approvals', [
            'id' => $approval->id, 'status' => 'consumed', 'version' => $approval->version,
            'consumed_at' => $approval->getRawOriginal('consumed_at'), 'updated_at' => $approval->getRawOriginal('updated_at'),
        ]);
        $this->assertSame(1, $order->reviews()->where('action', 'seller_submitted_to_finance')->count());
        $this->assertSame(1, DB::table('activity_logs')->where('action', 'preinvoice_submitted')->count());
        $this->assertSame(1, DB::table('notifications')->where('type', 'preinvoice_submitted')->count());
        $this->assertDatabaseCount('warehouse_sales_limit_approvals', 1);
        $this->assertDatabaseCount('warehouse_sales_quota_outbox', 2);
        Http::assertSentCount(1);
    }
}
