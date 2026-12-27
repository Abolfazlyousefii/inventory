<?php

namespace Tests\Feature;

use App\Models\{Cheque, Customer, InvoicePayment, PreinvoiceDraftReservation, PreinvoiceOrder, User, WarehouseStock};
use App\Services\PreinvoiceReservationService;
use App\Support\{JalaliDate, SalesWorkflow};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

require_once __DIR__.'/../Support/LargePayloadFixtures.php';

final class SalesWorkflowReferralTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private User $manager;
    private PreinvoiceOrder $order;
    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['sales_workflow.enabled' => true, 'tracking_sms.enabled' => false]);
        Http::fake();
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(16, 0));
        $this->seller = $this->staff('preinvoices');
        $this->manager = $this->staff('manager_review');
        $customer = Customer::factory()->create();
        $customer->assignment()->create(['seller_id' => $this->seller->id]);
        $this->payload = largePayloadPost(largePayloadProducts(1), [
            'sales_note' => 'بررسی فروش چکی', 'customer_id' => $customer->id, 'customer_mobile' => $customer->mobile,
        ]);
        $this->actingAs($this->seller)->post(route('preinvoice.draft.save'), $this->payload)->assertSessionHasNoErrors();
        $this->order = PreinvoiceOrder::with('items')->sole();
    }

    private function staff(string $page): User
    {
        $key = 'page.sales.'.$page;
        $permission = Permission::where('key', $key)->first() ?? Permission::findOrCreate($key, 'web');
        $permission->forceFill(['key' => $key])->save();
        $role = Role::findOrCreate('referral-'.$page, 'web');
        $role->givePermissionTo($permission);
        $user = User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => $page === 'preinvoices']);
        $user->assignRole($role);

        return $user;
    }

    private function version(): string
    {
        return SalesWorkflow::version($this->order->refresh());
    }

    private function referToSeller(string $reason): string
    {
        $this->actingAs($this->manager)->post(route('sales-workflow.act', [$this->order, 'return']), [
            'version' => $this->version(), 'note' => $reason,
        ])->assertSessionHasNoErrors()->assertSessionHas('success', fn ($message) => str_contains($message, $this->seller->name));
        $version = $this->version();
        $this->assertSame('returned', $this->order->sales_stage);
        $this->actingAs($this->seller)->get(route('preinvoice.my.index', ['tab' => 'needs-correction']))
            ->assertOk()->assertSeeText($reason);
        $this->get(route('preinvoice.draft.edit', $this->order->uuid))->assertOk()->assertSeeText($reason)
            ->assertSee('name="sales_referral_version" value="'.$version.'"', false);

        return $version;
    }

    public function test_repeated_returns_require_the_latest_decision_and_preserve_the_first_reservation(): void
    {
        $deadline = $this->order->stock_frozen_until->timestamp;
        $finance = $this->staff('preinvoice_finance_review');
        // A reviewer with both roles must not advance two stages with a double click.
        $finance->assignRole('referral-manager_review');
        $this->actingAs($this->manager)->post(route('sales-workflow.act', [$this->order, 'approve']), [
            'version' => $this->version(), 'note' => 'توافق اولیه',
            'quantities' => [$this->order->items->sole()->id => 2],
            'payment' => ['cash' => 1000, 'rate' => 3, 'cheques' => [
                ['due_date' => JalaliDate::date(now()->addDays(30)), 'amount' => ''],
            ]],
        ])->assertSessionHasNoErrors();
        $this->travel(3)->hours();
        $return = route('sales-workflow.act', [$this->order, 'return']);
        $decision = ['version' => $this->version(), 'note' => 'استعلام چک ناموفق بود'];
        $this->actingAs($finance)->postJson($return, ['note' => '   '] + $decision)
            ->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->post($return, $decision)->assertSessionHasNoErrors();
        $this->postJson($return, $decision)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertCount(1, $this->order->sales_terms['plan']['cheques']);
        $this->actingAs($this->manager)->get(route('sales-workflow.show', $this->order))
            ->assertOk()->assertSee($decision['note']);
        $first = $this->referToSeller('با مشتری هماهنگ کنید');
        $update = route('preinvoice.draft.update', $this->order->uuid);
        $correction = ['sales_note' => 'درخواست اصلاح شد', 'sales_referral_version' => $first] + $this->payload;
        $other = $this->staff('preinvoices');
        $this->actingAs($other)->get(route('preinvoice.my.index', ['tab' => 'needs-correction']))
            ->assertOk()->assertDontSeeText('با مشتری هماهنگ کنید');
        $this->putJson($update, $correction)->assertForbidden();
        $this->actingAs($this->seller)->putJson($update, $this->payload)->assertUnprocessable()->assertJsonValidationErrors('preinvoice');
        $this->put($update, $correction)->assertSessionHasNoErrors();
        $this->assertNull($this->order->refresh()->sales_terms);

        $this->travel(2)->hours();
        $latest = $this->referToSeller('تعداد را هم بررسی کنید');
        $this->assertNotSame($first, $latest);
        $this->put($update, $correction)->assertSessionHasErrors('preinvoice')
            ->assertRedirect(route('preinvoice.my.index', ['tab' => 'needs-correction']));
        $this->assertSame($latest, $this->version());
        $this->put($update, ['sales_note' => 'تعداد تأیید شد', 'sales_referral_version' => $latest] + $correction)
            ->assertSessionHasNoErrors();
        $this->assertSame('manager', $this->order->refresh()->sales_stage);
        $this->assertSame([$this->seller->id, $this->manager->id, $finance->id, $this->manager->id, $this->seller->id,
            $this->manager->id, $this->seller->id], array_column($this->order->sales_history, 'user_id'));
        $this->assertSame('تعداد تأیید شد', collect($this->order->sales_history)->last()['note']);
        $this->assertSame($deadline, $this->order->stock_frozen_until->timestamp);
        $this->assertSame($deadline, PreinvoiceDraftReservation::whereNull('released_at')->sole()->expires_at->timestamp);
        $this->assertSame(998, (int) WarehouseStock::sole()->quantity);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertSame(0, InvoicePayment::count());
        $this->assertSame(0, Cheque::count());
    }

    public function test_a_stale_return_form_cannot_open_another_reservation_after_expiry(): void
    {
        $version = $this->referToSeller('بازبینی تعداد');
        $this->travel(24)->hours();
        $this->assertTrue(app(PreinvoiceReservationService::class)->expireOrderIfFrozenUntilPassed($this->order));
        $this->putJson(route('preinvoice.draft.update', $this->order->uuid), [
            'sales_referral_version' => $version,
        ] + $this->payload)->assertUnprocessable()->assertJsonValidationErrors('preinvoice');
        $this->assertSame(PreinvoiceOrder::STATUS_RESERVATION_EXPIRED, $this->order->refresh()->status);
        $this->assertSame(1000, (int) WarehouseStock::sole()->quantity);
        $this->assertCount(2, $this->order->sales_history);
    }
}
