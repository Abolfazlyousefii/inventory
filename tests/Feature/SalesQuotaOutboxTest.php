<?php

namespace Tests\Feature;

use App\Models\AccessPermission;
use App\Models\ActivityLog;
use App\Models\SalesQuotaApproval;
use App\Models\User;
use App\Services\SalesActivity\Access;
use App\Services\SalesQuotaAccess;
use App\Services\SalesQuotaApprovalService;
use App\Services\SalesQuotaOutboxService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesQuotaOutboxTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $seller;
    private SalesQuotaOutboxService $outbox;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'sms.default' => 'melipayamak', 'services.melipayamak.token' => 'fake-local-token',
            'sales-quota.request_pattern' => '901', 'sales-quota.result_pattern' => '902',
            'sales-quota.otp_pattern' => '904',
            'sales-quota.outbox_max_attempts' => 1,
        ]);
        PermissionCatalog::syncToDatabase();
        $attrs = ['is_active' => true, 'can_access_erp' => true, 'profile_contact_phone' => null];
        $this->manager = User::factory()->create($attrs + ['phone' => '09121110001']);
        $this->seller = User::factory()->create($attrs + ['phone' => '09121110002', 'manager_id' => $this->manager->id]);
        $this->manager->permissions()->attach(AccessPermission::query()
            ->whereIn('key', [SalesQuotaAccess::APPROVE_PERMISSION, Access::VIEW])->pluck('id')->all());
        $this->seller->permissions()->attach(AccessPermission::where('key', 'page.sales.preinvoices')->firstOrFail()->id);
        $this->outbox = app(SalesQuotaOutboxService::class);
    }

    private function approval(string $status, int $orderId = 11): SalesQuotaApproval
    {
        return SalesQuotaApproval::query()->create([
            'uuid' => (string) Str::uuid(), 'request_key' => (string) Str::uuid(),
            'preinvoice_order_id' => $orderId, 'preinvoice_uuid' => '000'.$orderId,
            'rule_id' => 1, 'rule_version' => 1, 'period_id' => 1,
            'requester_id' => $this->seller->id, 'seller_id' => $this->seller->id,
            'approver_id' => $this->manager->id, 'customer_id' => 23,
            'status' => $status, 'reason' => 'درخواست بررسی بیشتر', 'fingerprint' => str_repeat('a', 64),
            'items_snapshot' => [], 'requested_at' => now(), 'expires_at' => now()->addHour(),
            'approval_expires_at' => $status === 'approved' ? now()->addMinutes(30) : null,
        ]);
    }

    public function test_request_and_decisions_are_deduplicated_and_use_the_correct_recipient_and_parameters(): void
    {
        Http::fake(['*' => Http::response(['recId' => 1])]);
        $this->mock(SalesQuotaApprovalService::class)->shouldReceive('displayStatus')->twice()
            ->andReturnUsing(fn ($approval) => $approval->status);

        $request = $this->approval('pending');
        $approved = $this->approval('approved', 12);
        $rejected = $this->approval('rejected', 13);
        $this->outbox->stage($request, 'request', $this->manager->id);
        $this->outbox->stage($request, 'request', $this->manager->id);
        $this->outbox->stage($approved, 'decision_approved', $this->seller->id);
        $this->outbox->stage($rejected, 'decision_rejected', $this->seller->id);

        $this->assertSame(3, $this->outbox->dispatch()['sent']);
        $this->assertSame(0, $this->outbox->dispatch()['claimed']);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r['bodyId'] === 901 && $r['to'] === $this->manager->phone
            && $r['args'] === ['00011', $this->seller->name]);
        Http::assertSent(fn (Request $r) => $r['bodyId'] === 902 && $r['to'] === $this->seller->phone
            && $r['args'] === ['00012', 'تأیید']);
        Http::assertSent(fn (Request $r) => $r['bodyId'] === 902 && $r['to'] === $this->seller->phone
            && $r['args'] === ['00013', 'رد']);
    }

    public function test_the_result_template_cannot_reuse_the_request_or_otp_id(): void
    {
        Http::fake();
        foreach (['000901', '904'] as $i => $duplicate) {
            config(['sales-quota.result_pattern' => $duplicate]);
            $this->outbox->stage($this->approval('rejected', 20 + $i), 'decision_rejected', $this->seller->id);
            $this->assertSame(1, $this->outbox->dispatch()['failed']);
        }
        Http::assertNothingSent();
    }

    public function test_late_expired_superseded_and_no_longer_authorized_events_are_skipped(): void
    {
        Http::fake();
        $this->mock(SalesQuotaApprovalService::class)->shouldReceive('displayStatus')->once()->andReturn('pending');
        $expired = $this->approval('pending');
        $expired->update(['expires_at' => now()->subMinute()]);
        $this->outbox->stage($expired, 'request', $this->manager->id);
        $this->outbox->stage($this->approval('consumed', 12), 'decision_approved', $this->seller->id);
        $this->outbox->stage($this->approval('rejected', 13), 'decision_rejected', $this->seller->id);
        $this->approval('pending', 13);
        $this->outbox->stage($this->approval('pending', 14), 'request', $this->manager->id);
        $this->seller->update(['manager_id' => null]);
        $this->outbox->stage($this->approval('rejected', 15), 'decision_rejected', $this->seller->id);
        $this->seller->permissions()->detach();
        $this->assertSame(5, $this->outbox->dispatch()['skipped']);
        $this->assertSame(5, DB::table('warehouse_sales_quota_outbox')->where('status', 'skipped')->whereNull('sent_at')->count());
        Http::assertNothingSent();
    }

    public function test_log_driver_or_missing_pattern_never_falls_back_to_plaintext_or_counts_as_sent(): void
    {
        Http::fake();
        config(['sms.default' => 'log']);
        $this->outbox->stage($this->approval('rejected'), 'decision_rejected', $this->seller->id);
        $this->assertSame(1, $this->outbox->dispatch()['failed']);
        config(['sms.default' => 'melipayamak', 'sales-quota.result_pattern' => '']);
        $this->outbox->stage($this->approval('rejected', 12), 'decision_rejected', $this->seller->id);
        $this->assertSame(1, $this->outbox->dispatch()['failed']);
        $this->assertSame(2, DB::table('warehouse_sales_quota_outbox')->where('status', 'failed')->whereNull('sent_at')->count());
        Http::assertNothingSent();
    }

    public function test_manual_retry_reuses_one_event_without_changing_the_decision(): void
    {
        Http::fake(['*' => Http::sequence()->push(['recId' => 0])->push(['recId' => 123])]);
        $rejected = $this->approval('rejected');
        $this->outbox->stage($rejected, 'decision_rejected', $this->seller->id);
        $this->assertSame(1, $this->outbox->dispatch()['failed']);
        $row = DB::table('warehouse_sales_quota_outbox')->where('approval_id', $rejected->id)->sole();
        $this->outbox->retry($this->manager->fresh(), $rejected, (int) $row->id);
        $this->assertSame(1, $this->outbox->dispatch()['sent']);
        $this->assertSame('rejected', $rejected->fresh()->status);
        $this->assertDatabaseCount('warehouse_sales_quota_outbox', 1);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r['bodyId'] === 902 && $r['args'] === ['00011', 'رد']);
        $events = ActivityLog::query()->where('subject_type', SalesQuotaApproval::class)
            ->where('subject_id', $rejected->id)->where('action', 'like', 'sales_quota_sms_%')->orderBy('id')->get();
        $this->assertSame(['sales_quota_sms_failed', 'sales_quota_sms_retry', 'sales_quota_sms_sent'], $events->pluck('action')->all());
        $this->assertSame($this->manager->id, (int) $events[1]->user_id);
        foreach ($events as $event) {
            $this->assertSame((int) $row->id, $event->properties['outbox_id']);
            $this->assertStringNotContainsString($this->seller->phone, json_encode($event->properties, JSON_THROW_ON_ERROR));
        }
    }
}
