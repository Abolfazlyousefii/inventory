<?php

namespace App\Services;

use App\Models\SalesQuotaApproval;
use App\Models\User;
use App\Services\Sms\Drivers\LogDriver;
use App\Services\Sms\SmsManager;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SalesQuotaOutboxService
{
    public function __construct(
        private readonly SmsManager $sms,
        private readonly SalesQuotaAccess $access,
    ) {}

    public function stage(SalesQuotaApproval $approval, string $eventType, int $recipientUserId): void
    {
        if (!in_array($eventType, ['request', 'decision_approved', 'decision_rejected'], true)) {
            throw new RuntimeException('Unsupported sales quota outbox event.');
        }
        $dedupe = hash('sha256', $eventType.':'.$approval->id.':'.$recipientUserId);
        DB::table('warehouse_sales_quota_outbox')->insertOrIgnore([
            'approval_id' => $approval->id,
            'status' => 'pending',
            'event_type' => $eventType,
            'recipient_user_id' => $recipientUserId,
            'dedupe_key' => $dedupe,
            'attempts' => 0,
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function dispatch(int $limit = 50): array
    {
        $sent = 0;
        $failed = 0;
        $claimed = 0;
        $skipped = 0;
        $maxAttempts = max(1, (int) config('sales-quota.outbox_max_attempts', 8));

        for ($i = 0; $i < $limit; $i++) {
            $claim = (string) Str::uuid();
            $row = DB::transaction(function () use ($claim) {
                $query = DB::table('warehouse_sales_quota_outbox')->where('status', 'pending')
                    ->where('available_at', '<=', now())
                    ->where(fn ($q) => $q->whereNull('locked_until')->orWhere('locked_until', '<=', now()))
                    ->orderBy('id')->lockForUpdate();
                $item = $query->first();
                if (!$item) return null;
                $attempts = (int) $item->attempts + 1;
                DB::table('warehouse_sales_quota_outbox')->where('id', $item->id)->update([
                    'attempts' => $attempts,
                    'claimed_by' => $claim,
                    'locked_until' => now()->addSeconds(max(60, (int) config('sales-quota.outbox_lock_seconds', 120))),
                    'updated_at' => now(),
                ]);
                $item->attempts = $attempts;
                return $item;
            }, 3);

            if (!$row) break;

            $claimed++;
            $error = null;
            $next = now();
            try {
                $state = $this->sendIfCurrent($row) ? 'sent' : 'skipped';
            } catch (Throwable $exception) {
                $attempts = (int) $row->attempts;
                $state = $attempts >= $maxAttempts ? 'failed' : 'pending';
                $error = class_basename($exception);
                if ($state === 'pending') {
                    $base = max(1, (int) config('sales-quota.outbox_retry_base_seconds', 30));
                    $next = now()->addSeconds(min(3600, $base * (2 ** min(7, $attempts - 1))));
                }
            }

            // Only the owner of the claim can record its outcome. An audit failure cannot requeue an accepted SMS.
            $updated = DB::table('warehouse_sales_quota_outbox')->where('id', $row->id)->where('claimed_by', $claim)->update([
                'status' => $state, 'available_at' => $next, 'sent_at' => $state === 'sent' ? now() : null,
                'last_error' => $error, 'claimed_by' => null, 'locked_until' => null, 'updated_at' => now(),
            ]);
            if ($updated !== 1) continue;
            $this->audit($row, $state);
            if ($state === 'sent') $sent++;
            elseif ($state === 'skipped') $skipped++;
            else $failed++;
        }

        return compact('claimed', 'sent', 'failed', 'skipped');
    }

    public function retry(User $manager, SalesQuotaApproval $approval, int $outboxId): void
    {
        abort_unless($this->access->canReviewRequest($manager, $approval), 403);
        $row = DB::table('warehouse_sales_quota_outbox')->where('id', $outboxId)
            ->where('approval_id', $approval->id)->where('status', 'failed')->first();
        abort_unless($row && $this->isCurrent($approval, $row), 409, 'این پیامک دیگر به وضعیت فعلی درخواست مربوط نیست و ارسال نمی‌شود.');
        $updated = DB::table('warehouse_sales_quota_outbox')->where('id', $outboxId)
            ->where('approval_id', $approval->id)->where('status', 'failed')
            ->update([
                'status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'last_error' => null,
                'claimed_by' => null, 'locked_until' => null, 'updated_at' => now(),
            ]);
        abort_unless($updated === 1, 409, 'این پیامک در وضعیت ناموفق قابل ارسال مجدد نیست.');
        $this->audit($row, 'retry', (int) $manager->id);
    }

    private function audit(object $row, string $state, ?int $actorId = null): void
    {
        $description = match ($state) {
            'sent' => 'سامانه پیامک، اعلان را پذیرفت.',
            'skipped' => 'اعلان با وضعیت یا دسترسی فعلی سازگار نبود و ارسال نشد.',
            'pending' => 'ارسال اعلان ناموفق بود. تلاش بعدی زمان‌بندی شد.',
            'failed' => 'ارسال اعلان پس از آخرین تلاش ناموفق بود.',
            'retry' => 'مدیر ارسال دوباره اعلان را درخواست کرد.',
        };
        $metadata = [
            'outbox_id' => (int) $row->id, 'approval_id' => (int) $row->approval_id,
            'event_type' => $row->event_type, 'attempts' => (int) $row->attempts, 'state' => $state,
        ];
        try {
            $approval = SalesQuotaApproval::query()->findOrFail($row->approval_id, ['id']);
            ActivityLogger::logForActor($actorId, 'sales_quota_sms_'.$state, $approval, $description, $metadata);
        } catch (Throwable) {
            Log::warning('Quota notification audit unavailable.', $metadata);
        }
    }

    private function isCurrent(SalesQuotaApproval $approval, object $row): bool
    {
        $status = match ($row->event_type) {
            'request' => 'pending',
            'decision_approved' => $approval->auto_submitted_at ? 'consumed' : 'approved',
            'decision_rejected' => 'rejected',
            default => null,
        };
        $recipient = $row->event_type === 'request' ? $approval->currentReviewerId() : $approval->requester_id;
        if (!$status || $approval->status !== $status || (int) $recipient !== (int) $row->recipient_user_id) {
            return false;
        }
        if ($status === 'pending' && !$approval->expires_at?->isFuture()) return false;
        if ($status === 'approved' && !$approval->approval_expires_at?->isFuture()) return false;
        if (SalesQuotaApproval::query()->where('preinvoice_order_id', $approval->preinvoice_order_id)
            ->where('id', '>', $approval->id)->exists()) {
            return false;
        }

        // Re-evaluate the live rule and document outside the worker's claim transaction.
        return $status === 'rejected' || app(SalesQuotaApprovalService::class)->displayStatus($approval) === $status;
    }

    private function sendIfCurrent(object $row): bool
    {
        $approval = SalesQuotaApproval::query()->with(['requester', 'seller'])->find($row->approval_id);
        if (!$approval || !$this->isCurrent($approval, $row)) return false;

        $recipient = User::query()->activeErpUsers()->whereKey($row->recipient_user_id)->first();
        if (!$recipient) return false;
        $canReceive = $row->event_type === 'request'
            ? $this->access->canAct($recipient, $approval)
            : $this->access->canRequest($recipient);
        if (!$canReceive) return false;
        $phone = $row->event_type === 'request'
            ? $this->access->reviewPhone($recipient) : $this->access->normalizedPhone($recipient);
        if (!$phone) throw new RuntimeException('Recipient phone is unavailable.');

        $number = (string) ($approval->preinvoice_uuid ?: $approval->order?->uuid);
        if ($number === '') return false;
        [$patternKey, $parameters] = match ($row->event_type) {
            'request' => [
                'request_pattern',
                [$number, (string) ($approval->seller?->name ?: $approval->requester?->name ?: '')],
            ],
            // The approved result template supplies the verb «شد» after the second placeholder.
            'decision_approved' => ['result_pattern', [$number, 'تأیید']],
            'decision_rejected' => ['result_pattern', [$number, 'رد']],
        };

        // A log entry or an unapproved plain-text fallback must never count as a sent quota SMS.
        $pattern = trim((string) config('sales-quota.'.$patternKey, ''));
        if (!ctype_digit($pattern) || (int) $pattern <= 0 || (string) (int) $pattern !== ltrim($pattern, '0')
            || $this->sms->driver() instanceof LogDriver) {
            throw new RuntimeException('Sales quota SMS is not configured.');
        }
        foreach (['otp_pattern', 'request_pattern', 'result_pattern'] as $key) {
            if ($key !== $patternKey && ltrim(trim((string) config('sales-quota.'.$key)), '0') === ltrim($pattern, '0')) {
                throw new RuntimeException('Sales quota SMS patterns must be distinct.');
            }
        }

        // The driver validates provider acceptance and throws on failure.
        $this->sms->sendPattern($phone, $pattern, $parameters);
        return true;
    }
}
