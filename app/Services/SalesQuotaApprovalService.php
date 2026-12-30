<?php

namespace App\Services;

use App\Models\PreinvoiceOrder;
use App\Exceptions\SalesQuotaOtpConfigurationException;
use App\Exceptions\SmsDeliveryException;
use App\Models\SalesQuotaApproval;
use App\Models\User;
use App\Models\WarehouseSalesLimitRule;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SalesQuotaApprovalService
{
    public const TEAM_GUIDANCE = 'فروشنده یا ثبت‌کنندهٔ پیش‌فاکتور در تیم مدیر تأییدکننده نیست. از مسئول فروش بخواهید «مدیر مستقیم» را در بخش «مشخصات سازمانی» بررسی کند. پس از اصلاح، «بررسی وضعیت» را بزنید.';

    public function __construct(
        private readonly SalesQuotaAccess $access,
        private readonly SalesQuotaOtpMessenger $otpMessenger,
        private readonly SalesQuotaOutboxService $outbox,
        private readonly NotificationService $notifications,
    ) {}

    /** Read-only preview. Creating a request and submitting to finance both repeat the assessment. */
    public function preview(User $actor, array $input): array
    {
        abort_unless($this->access->canRequest($actor), 403);
        $order = PreinvoiceOrder::query()->where('created_by', $actor->id)->where('uuid', $input['draft_uuid'])->firstOrFail();
        $normal = ['status'=>'normal', 'items'=>[], 'message'=>'برای این سند نیازی به درخواست افزایش سهمیه نیست.'];
        if ($order->external_order_id || !Schema::hasColumn('warehouse_sales_limit_rules', 'enabled_at')) return $normal;
        // The coverage snapshot can contain the entire catalogue. Only the matching live rows are needed here.
        $rules = WarehouseSalesLimitRule::whereNotNull('enabled_at')->whereNull('archived_at')
            ->where('settings->level', WeeklySalesQuotaPeriod::LEVEL)
            ->get(['id','version','settings','enabled_at','archived_at'])
            ->filter(fn ($rule) => WeeklySalesQuotaPeriod::hasStarted($rule->settings));
        if ($rules->isEmpty()) return $normal;
        $rule = $this->weeklyRule($rules);
        abort_unless(app(SalesDocumentAccessService::class)->canSellerEditPreinvoiceItems($order, $actor), 409, 'پیش‌فاکتور دیگر قابل ویرایش نیست.');
        $doc = SalesQuotaDocument::forRequest($order, $input);
        $assessment = app(SalesLimitGuard::class)->assessWeeklyOrder($order, $rule, true,
            SalesQuotaDocument::centralQuantities($doc['lines']), false);
        $items = array_values(array_filter($assessment['results'], fn ($row) => $row['result'] !== 'normal'));
        if (!$items) return $normal;
        $response = ['items'=>$items, 'requires_executive'=>in_array('absolute_limit', array_column($items, 'result'), true), 'document_version'=>$this->reviewVersion($doc, $order, $rule, $assessment)];
        try {
            $this->assertRequestable($items, $order, $rule);
            $independent = WarehouseSalesLimitRule::whereNotNull('enabled_at')->whereNull('archived_at')
                ->where('id', '!=', $rule->id)->orderBy('id')->get();
            app(SalesLimitGuard::class)->checkIndependentLimits($order, $independent, $assessment['quantities'], false);
            $this->assertExceptionsEnabled($rule);
        } catch (ValidationException $error) {
            return $response + ['status'=>'blocked', 'message'=>collect($error->errors())->flatten()->first()];
        }
        if (!$this->eligibleApprover($actor, $order, $rule)) {
            if ($this->access->usesAllSellersScope()) {
                return $response + ['status'=>'blocked', 'message'=>self::SELF_APPROVAL_GUIDANCE];
            }
            return $response + ['status'=>'blocked', 'review_blocker'=>'team', 'message'=>self::TEAM_GUIDANCE];
        }
        // A seller may have an old tab or a newly restored reporting line. Reuse a matching live request.
        $approval = SalesQuotaApproval::where('preinvoice_order_id', $order->id)->where('requester_id', $actor->id)
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('status','approved')->where('approval_expires_at','>',now()))
                ->orWhere(fn ($q) => $q->where('status','pending')->where('expires_at','>',now())))
            ->latest('id')->first();
        if ($approval && $this->matchesSnapshot($approval, $order, $rule, $assessment, $doc['lines'])) {
            if ($approval->status === 'approved') return $normal + ['active_request_status'=>'approved'];
            return $response + ['status'=>'approval_required', 'active_request_status'=>'pending', 'stage'=>$approval->executive_id ? 'executive' : 'manager',
                'message'=>$approval->executive_id ? 'درخواست در انتظار تصمیم مدیر اجرایی است.' : 'درخواست فعلی در انتظار تأیید مدیر فروش است. نیازی به ارسال دوباره نیست.'];
        }
        return $response + ['status'=>'approval_required', 'message'=>'تعداد و مانده سهمیه هر تنوع را بررسی کنید و دلیل درخواست را بنویسید.'];
    }

    private function reviewVersion(array $doc, PreinvoiceOrder $order, WarehouseSalesLimitRule $rule, array $assessment): string
    {
        $intent = $order->status === PreinvoiceOrder::STATUS_DRAFT && \App\Support\SalesWorkflow::enabled()
            ? SalesQuotaSubmission::snapshot($order, false) : null;
        return hash('sha256', json_encode([$doc['version'], $intent, $this->fingerprint($order, $rule, $assessment, $doc['lines']),
            array_map(fn ($row) => [$row['key'], $row['used'], $row['base_quantity'], $row['result']], $assessment['results'])], JSON_THROW_ON_ERROR));
    }

    private const SELF_APPROVAL_GUIDANCE = 'مدیر فروش نمی‌تواند درخواست خودش یا پیش‌فاکتوری را که فروشندهٔ آن است تأیید کند. برای ادامه، تعداد را به سهمیهٔ عادی کاهش دهید.';

    private function eligibleApprover(User $actor, PreinvoiceOrder $order, WarehouseSalesLimitRule $rule): ?User
    {
        $manager = $this->access->assignedApprover($rule->settings);
        return $manager && $this->access->covers($manager, (int) $actor->id, (int) $order->seller_id) ? $manager : null;
    }

    /** Resolve an unsaved returned-order proposal against its original document, under the same checks as a draft. */
    public function assessmentForApproval(SalesQuotaApproval $approval, PreinvoiceOrder $order, WarehouseSalesLimitRule $rule, bool $lock): array
    {
        $proposal = SalesQuotaDocument::proposal($approval);
        $assessment = app(SalesLimitGuard::class)->assessWeeklyOrder($order, $rule, true,
            $proposal === null ? null : SalesQuotaDocument::centralQuantities($proposal), $lock);
        if ($proposal !== null) {
            $assessment['proposed_lines'] = $proposal;
        }
        return $assessment;
    }

    public function request(User $actor, string $draftUuid, string $reason, string $requestKey, array $input = []): SalesQuotaApproval
    {
        abort_unless($this->access->canRequest($actor), 403);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1500) {
            throw ValidationException::withMessages(['reason' => 'دلیل درخواست باید بین ۵ تا ۱۵۰۰ نویسه باشد.']);
        }
        if (!Str::isUuid($requestKey)) {
            throw ValidationException::withMessages(['request_key' => 'شناسه درخواست معتبر نیست؛ دوباره تلاش کنید.']);
        }

        // A missing seller notification destination is handled by the outbox.
        // Only the assigned manager needs a verified delivery channel to authorize a decision.
        return DB::transaction(function () use ($actor, $draftUuid, $reason, $requestKey, $input) {
            $actor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->access->canRequest($actor), 403);
            $guard = app(SalesLimitGuard::class);
            $lockedRules = $guard->lockRules();
            $order = PreinvoiceOrder::query()->where('uuid', $draftUuid)->where('created_by', $actor->id)
                ->lockForUpdate()->firstOrFail();
            abort_unless(SalesQuotaDocument::editableStage($order), 409, 'فقط پیش‌فاکتور قابل ویرایش می‌تواند درخواست سهمیه داشته باشد.');
            abort_if($order->external_order_id, 422, 'سفارش خارجی سایت خارج از دامنه سهمیه هفتگی است.');
            abort_unless($order->customer_id, 422, 'برای درخواست سهمیه، مشتری پیش‌فاکتور باید مشخص باشد.');

            $duplicate = SalesQuotaApproval::query()->where('requester_id', $actor->id)->where('request_key', $requestKey)->lockForUpdate()->first();
            if ($duplicate) {
                abort_unless((int) $duplicate->preinvoice_order_id === (int) $order->id, 409, 'شناسه درخواست قبلاً برای سند دیگری استفاده شده است.');
                // A replay cannot be used to bind a request key to another saved document version.
                if (isset($input['products'])) {
                    $retry = SalesQuotaDocument::forRequest($order, $input);
                    abort_unless($retry['lines'] === SalesQuotaDocument::canonical($duplicate->document_snapshot ?? [])
                        && (int) $duplicate->customer_id === (int) $order->customer_id, 409,
                        'اقلام تغییر کرده‌اند. سهمیه را دوباره بررسی کنید.');
                }
                return $this->sellerStatus($duplicate, $actor, $order);
            }

            $rule = $this->weeklyRule($lockedRules);
            $this->assertExceptionsEnabled($rule);
            $approver = $this->eligibleApprover($actor, $order, $rule)
                ?? throw ValidationException::withMessages(['request' => $this->access->usesAllSellersScope()
                    ? self::SELF_APPROVAL_GUIDANCE : self::TEAM_GUIDANCE]);
            abort_unless(WeeklySalesQuotaPeriod::hasStarted($rule->settings), 409, 'دوره سهمیه هنوز شروع نشده است.');
            abort_unless(app(SalesDocumentAccessService::class)->canSellerEditPreinvoiceItems($order, $actor), 409, 'سند قابل ویرایش نیست.');
            $doc = SalesQuotaDocument::forRequest($order, $input);
            $assessment = $guard->assessWeeklyOrder($order, $rule, true, SalesQuotaDocument::centralQuantities($doc['lines']));
            $this->assertRequestable($assessment['results'], $order, $rule);
            $guard->checkIndependentLimits($order, $lockedRules, $assessment['quantities'], true);
            if (isset($input['document_version']) && !hash_equals($this->reviewVersion($doc, $order, $rule, $assessment), $input['document_version'])) {
                abort(409, 'پیش‌فاکتور یا مصرف سهمیه تغییر کرده است. جزئیات را دوباره بررسی کنید.');
            }
            $fingerprint = $this->fingerprint($order, $rule, $assessment, $doc['lines']);

            $existing = SalesQuotaApproval::query()->where('preinvoice_order_id', $order->id)
                ->whereIn('status', ['pending', 'approved'])->orderByDesc('id')->lockForUpdate()->first();
            $existingStillValid = $existing && (
                ($existing->status === 'pending' && $existing->expires_at?->isFuture())
                || ($existing->status === 'approved' && $existing->approval_expires_at?->isFuture())
            );
            if ($existingStillValid && $this->matchesSnapshot($existing, $order, $rule, $assessment, $doc['lines'])) {
                return $existing;
            }
            if ($existing && in_array($existing->status, ['pending', 'approved'], true)) {
                if ($existingStillValid) {
                    $this->markStale($existing);
                } else {
                    $this->markExpired($existing);
                }
            }

            $period = $assessment['period'];
            $expires = CarbonImmutable::now()->addHours((int) config('sales-quota.request_ttl_hours', 24));
            $periodEnd = CarbonImmutable::parse($period->ends_at, config('app.timezone'));
            if ($periodEnd->lessThan($expires)) $expires = $periodEnd;

            $submit = !empty($input['auto_submit']) && isset($input['document_version'])
                && $order->status === PreinvoiceOrder::STATUS_DRAFT && $doc['snapshot'] === null
                && filled($order->payment_terms_note) && \App\Support\SalesWorkflow::enabled();
            $approval = SalesQuotaApproval::query()->create([
                'submit_version' => $submit ? SalesQuotaSubmission::snapshot($order) : null,
                'uuid' => (string) Str::uuid(),
                'request_key' => $requestKey,
                'preinvoice_order_id' => $order->id,
                'preinvoice_uuid' => (string) $order->uuid,
                'rule_id' => $rule->id,
                'rule_version' => $rule->version,
                'version' => 1,
                'period_id' => $period->id,
                'requester_id' => $actor->id,
                'approver_id' => $approver->id,
                'customer_id' => $order->customer_id,
                'seller_id' => $order->seller_id ?: $order->created_by,
                'status' => 'pending',
                'reason' => $reason,
                'fingerprint' => $fingerprint,
                'document_version' => $doc['version'],
                'items_snapshot' => $this->snapshot($assessment['results']),
                'document_snapshot' => $doc['snapshot'] ?? $this->documentSnapshot($order),
                'requested_at' => now(),
                'expires_at' => $expires,
            ]);

            $reviewers = $this->access->delegatesFor($approval)->prepend($approver);
            foreach ($reviewers as $reviewer) {
                $role = $reviewer->is($approver) ? 'manager' : 'delegate:'.$reviewer->id;
                $this->notifications->notifyUserAfterCommit(
                    (int) $reviewer->id,
                    'sales_quota_request',
                    'درخواست سهمیه فروش جدید',
                    'درخواست سهمیه استثنایی برای پیش‌فاکتور '.$order->uuid.' ثبت شده است.',
                    route('commercial.special-sales.index', ['request' => $approval->uuid], false),
                    ['level' => 'warning', 'priority' => 'important', 'notifiable_type' => SalesQuotaApproval::class,
                        'notifiable_id' => $approval->id, 'unique_key' => 'sales_quota_request:'.$approval->uuid.':'.$role]
                );
            }
            $this->outbox->stage($approval, 'request', (int) $approver->id);
            ActivityLogger::log('sales_quota_requested', $approval, 'درخواست سهمیه استثنایی ثبت شد.', [
                'order_id' => $order->id, 'rule_id' => $rule->id, 'period_id' => $period->id,
                'requester_id' => $actor->id, 'approver_id' => $approver->id,
            ]);

            return $approval;
        }, 3);
    }

    /** A referral is consent to escalate only. It never grants any additional quantity. */
    public function forward(User $manager, string $uuid, int $version, string $note = ''): SalesQuotaApproval
    {
        abort_unless($this->access->canApprove($manager), 403);
        $note = trim($note);
        if (mb_strlen($note) > 1500) throw ValidationException::withMessages(['reason' => 'توضیح حداکثر ۱۵۰۰ نویسه باشد.']);
        return DB::transaction(function () use ($manager, $uuid, $version, $note) {
            $manager = User::query()->whereKey($manager->id)->lockForUpdate()->firstOrFail();
            $rules = app(SalesLimitGuard::class)->lockRules();
            $lookup = $this->access->assignedRequests($manager)->where('uuid', $uuid)->firstOrFail();
            $order = PreinvoiceOrder::query()->whereKey($lookup->preinvoice_order_id)->lockForUpdate()->firstOrFail();
            $approval = SalesQuotaApproval::query()->whereKey($lookup->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->access->canReviewRequest($manager, $approval), 403);
            $rule = $rules?->firstWhere('id', $approval->rule_id);
            abort_unless($rule && $this->access->approverId($rule->settings) === (int) $approval->approver_id, 403);
            abort_unless($approval->status === 'pending' && $approval->expires_at?->isFuture()
                && $approval->version === $version && $approval->requiresExecutive() && !$approval->executive_id,
                409, 'وضعیت درخواست تغییر کرده است. فهرست را دوباره باز کنید.');
            $this->assertExceptionsEnabled($rule);
            $assessment = $this->assessmentForApproval($approval, $order, $rule, true);
            if (!$this->matchesSnapshot($approval, $order, $rule, $assessment)) {
                $this->markStale($approval);
                return $approval->fresh();
            }
            $this->assertRequestable($assessment['results'], $order, $rule);
            $executive = $this->access->executiveFor((int) $order->created_by, (int) $order->seller_id, (int) $manager->id);
            abort_unless($executive, 409);
            $approval->update([
                'executive_id' => $executive->id, 'forwarded_by' => $manager->id, 'forwarded_at' => now(),
                'manager_delegate_id' => $this->decisionDelegate($approval, $manager), 'delegate_otp' => null,
                'forward_note' => $note ?: null, 'version' => $version + 1,
                'otp_hash' => null, 'otp_session_hash' => null, 'otp_recipient_hash' => null,
                'otp_challenge_id' => null, 'otp_expires_at' => null,
            ]);
            $this->notifications->notifyUserAfterCommit(
                (int) $executive->id, 'sales_quota_request', 'ارجاع فروش ویژه',
                'مدیر فروش پیش‌فاکتور '.$order->uuid.' را برای بررسی فروش بیش از ۵۰٪ ارجاع داد.',
                route('commercial.special-sales.index', ['request' => $approval->uuid], false),
                ['level'=>'warning', 'priority'=>'important', 'notifiable_type'=>SalesQuotaApproval::class,
                    'notifiable_id'=>$approval->id, 'unique_key'=>'sales_quota_request:'.$approval->uuid.':executive']
            );
            $this->outbox->stage($approval, 'request', (int) $executive->id);
            ActivityLogger::logForActor($manager->id, 'sales_quota_forwarded', $approval, 'مدیر فروش درخواست را به مدیر اجرایی ارجاع داد.',
                ['executive_id'=>$executive->id, 'order_id'=>$order->id, 'note'=>$note]);
            return $approval->fresh();
        }, 3);
    }

    private function requireFinalReviewer(SalesQuotaApproval $approval): void
    {
        if ($approval->requiresExecutive() !== (bool) $approval->executive_id) {
            throw ValidationException::withMessages(['request'=>'فروش بیش از ۵۰٪ باید ابتدا به مهندس دست‌آموز ارجاع شود.']);
        }
    }

    // Keep the actual first-stage decision even after the second reviewer's grant is withdrawn.
    private function decisionDelegate(SalesQuotaApproval $approval, User $actor): ?int
    {
        if ($approval->executive_id) return $approval->manager_delegate_id;
        return (int) $approval->approver_id === (int) $actor->id ? null : (int) $actor->id;
    }

    public function sendOtp(User $manager, string $uuid, string $sessionId, int $version = 0): int
    {
        if (!$this->access->canApprove($manager) && !$this->access->isExecutive($manager)) abort(403);
        abort_if($this->access->canApproveSystem($manager), 403);
        $managerLimitKey = 'sales-quota-otp-manager:'.$manager->id;
        if (RateLimiter::tooManyAttempts($managerLimitKey, (int) config('sales-quota.otp_manager_hourly_limit', 10))) {
            throw ValidationException::withMessages(['otp' => 'سقف ارسال کد برای حساب مدیر در یک ساعت به پایان رسیده است.']);
        }
        if ($sessionId === '') throw new RuntimeException('نشست مدیر فروش معتبر نیست.');

        $prepared = DB::transaction(function () use ($manager, $uuid, $sessionId, $version, $managerLimitKey) {
            $manager = User::query()->whereKey($manager->id)->lockForUpdate()->firstOrFail();
            $guard = app(SalesLimitGuard::class);
            $lockedRules = $guard->lockRules();
            $lookup = $this->access->reviewQueue($manager)->where('uuid', $uuid)->firstOrFail();
            $order = PreinvoiceOrder::query()->whereKey($lookup->preinvoice_order_id)->lockForUpdate()->firstOrFail();
            $approval = SalesQuotaApproval::query()->whereKey($lookup->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->access->canAct($manager, $approval), 403);
            if ($version > 0) abort_unless((int) $approval->version === $version, 409, 'درخواست به‌روز شده است؛ جزئیات را دوباره باز کنید.');
            $rule = $lockedRules?->firstWhere('id', $approval->rule_id);
            abort_unless($rule && $this->access->approverId($rule->settings) === (int) $approval->approver_id, 403);
            abort_unless($approval->status === 'pending' && $approval->expires_at?->isFuture(), 409, 'درخواست دیگر در انتظار تصمیم نیست یا منقضی شده است.');
            $this->assertExceptionsEnabled($rule);
            $this->requireFinalReviewer($approval);
            $otp = $approval->otpFor($manager->id);
            if ((int) $otp->otp_attempts >= (int) config('sales-quota.otp_max_attempts', 5)) {
                throw ValidationException::withMessages(['otp' => 'به دلیل تلاش‌های ناموفق، تأیید این درخواست قفل شده است.']);
            }
            try {
                $this->otpMessenger->assertConfigured();
            } catch (SalesQuotaOtpConfigurationException $exception) {
                throw ValidationException::withMessages(['otp' => $exception->getMessage()]);
            }
            // Persist the burst budget under the request lock. A quiet window restores sends, never guesses.
            $sent = (int) $otp->otp_send_count;
            if ($otp->otp_last_sent_at && $otp->otp_last_sent_at->lte(now()->subMinutes(15))) $sent = 0;
            if ($sent >= (int) config('sales-quota.otp_max_sends', 3)) {
                throw ValidationException::withMessages(['otp' => 'برای دریافت کد تازه، ۱۵ دقیقه از آخرین ارسال صبر کنید.']);
            }
            if ($otp->otp_last_sent_at && $otp->otp_last_sent_at->gt(now()->subSeconds((int) config('sales-quota.otp_resend_seconds', 60)))) {
                throw ValidationException::withMessages(['otp' => 'برای ارسال مجدد کد، کمی صبر کنید.']);
            }

            $assessment = $this->assessmentForApproval($approval, $order, $rule, true);
            if (!$this->matchesSnapshot($approval, $order, $rule, $assessment)) {
                $this->markStale($approval);
                return ['stale' => true];
            }
            try {
                $this->assertRequestable($assessment['results'], $order, $rule);
            } catch (ValidationException) {
                $this->markStale($approval);
                return ['stale' => true];
            }

            // Serialize burst checks with the manager row. Delivery failures still count.
            $requesterLimitKey = 'sales-quota-otp-requester:'.$approval->requester_id;
            if (RateLimiter::tooManyAttempts($managerLimitKey, (int) config('sales-quota.otp_manager_hourly_limit', 10))
                || RateLimiter::tooManyAttempts($requesterLimitKey, (int) config('sales-quota.otp_requester_hourly_limit', 10))) {
                throw ValidationException::withMessages(['otp' => 'سقف ارسال کد برای این مدیر یا درخواست‌کننده در یک ساعت به پایان رسیده است.']);
            }
            $code = (string) random_int(100000, 999999);
            $challenge = (string) Str::uuid();
            $phone = $this->access->reviewPhone($manager);
            abort_unless($phone, 422, 'شماره همراه مدیر فروش معتبر نیست.');
            $approval->saveOtpFor($manager->id, [
                'otp_challenge_id' => $challenge,
                'otp_hash' => $this->otpHash($this->challengeContext($approval, $challenge, $manager), $code),
                'otp_session_hash' => $this->sessionHash($sessionId),
                'otp_recipient_hash' => $this->recipientHash($phone),
                'otp_expires_at' => now()->addMinutes((int) config('sales-quota.otp_ttl_minutes', 5)),
                'otp_delivery_status' => 'pending',
                'otp_sent_at' => null,
                'otp_verified_at' => null,
                'otp_send_count' => $sent + 1,
                'otp_last_sent_at' => now(),
            ]);

            RateLimiter::hit($managerLimitKey, 3600);
            RateLimiter::hit($requesterLimitKey, 3600);
            return [
                'approval_id' => $approval->id,
                'challenge' => $challenge,
                'code' => $code,
                'manager' => $manager,
                'preinvoice_uuid' => (string) ($approval->preinvoice_uuid ?: $order->uuid),
                'version' => (int) $approval->version,
            ];
        }, 3);

        if (!empty($prepared['stale'])) {
            throw ValidationException::withMessages(['request' => 'اطلاعات پیش‌فاکتور یا مصرف سهمیه پس از درخواست تغییر کرده است؛ فروشنده باید درخواست جدید ثبت کند.']);
        }

        try {
            $this->otpMessenger->send($prepared['manager'], $prepared['preinvoice_uuid'], $prepared['code']);
        } catch (\Throwable $exception) {
            $this->finishOtpDelivery($prepared, false);
            $failure = $exception instanceof SmsDeliveryException ? $exception : null;
            $message = $exception instanceof SalesQuotaOtpConfigurationException
                ? $exception->getMessage()
                : $this->otpFailureMessage($failure?->reason);
            ActivityLogger::log('sales_quota_otp_delivery_failed', SalesQuotaApproval::find($prepared['approval_id']), $message, [
                'approval_id' => $prepared['approval_id'], 'manager_id' => $manager->id, 'exception' => class_basename($exception),
                'failure_reason' => $failure?->reason ?? ($exception instanceof SalesQuotaOtpConfigurationException ? 'configuration' : 'application'),
                'http_status' => $failure?->httpStatus,
                'provider_diagnostic' => $failure?->diagnostic,
            ]);
            throw ValidationException::withMessages(['otp' => $message]);
        }

        abort_unless($this->finishOtpDelivery($prepared, true), 409, 'وضعیت درخواست تغییر کرده است. کد ارسالی قابل استفاده نیست. جزئیات را دوباره باز کنید.');
        ActivityLogger::log('sales_quota_otp_sent', SalesQuotaApproval::find($prepared['approval_id']), 'پیامک کد تأیید برای مدیر تأییدکننده ارسال شد.', [
            'approval_id' => $prepared['approval_id'], 'manager_id' => $manager->id,
        ]);

        return (int) $prepared['version'];
    }

    private function finishOtpDelivery(array $prepared, bool $sent): bool
    {
        // The other reviewer may have finished the request while the provider was responding.
        return DB::transaction(function () use ($prepared, $sent) {
            $approval = SalesQuotaApproval::query()->lockForUpdate()->find($prepared['approval_id']);
            if (!$approval || $approval->status !== 'pending' || $approval->version !== $prepared['version']
                || !$approval->expires_at?->isFuture()) return false;
            $id = (int) $prepared['manager']->id;
            $otp = $approval->otpFor($id);
            if ($otp->otp_challenge_id !== $prepared['challenge'] || $otp->otp_delivery_status !== 'pending'
                || !$otp->otp_expires_at?->isFuture()) return false;
            $approval->saveOtpFor($id, $sent ? ['otp_delivery_status' => 'sent', 'otp_sent_at' => now()] : [
                'otp_delivery_status' => 'failed', 'otp_hash' => null, 'otp_session_hash' => null,
                'otp_recipient_hash' => null, 'otp_challenge_id' => null, 'otp_expires_at' => null,
            ]);
            return true;
        }, 3);
    }

    private function otpFailureMessage(?string $reason): string
    {
        return match ($reason) {
            'credentials' => 'ارتباط با حساب ملی‌پیامک تأیید نشد. از پشتیبانی بخواهید کلید اتصال و اطلاعات حساب پیامک را بررسی کند.',
            'access' => 'دسترسی به سرویس پیامک برقرار نشد. از پشتیبانی بخواهید مجوز وب‌سرویس و نشانی‌های مجاز اتصال را بررسی کند.',
            'pattern' => 'الگوی پیامک پذیرفته نشد. از پشتیبانی بخواهید شناسه و تأیید الگوی افزایش سهمیه را در ملی‌پیامک بررسی کند.',
            'parameters' => 'اطلاعات ارسالی با الگوی پیامک سازگار نیست. پشتیبانی باید جایگاه اول را برای شماره پیش‌فاکتور و جایگاه دوم را برای کد شش‌رقمی بررسی کند.',
            'credit' => 'لطفاً از مسئول سامانه بخواهید اعتبار حساب ملی‌پیامک را بررسی کند و پس از شارژ دوباره کد بگیرید.',
            'recipient' => 'ارسال به شماره ثبت‌شده مدیر ممکن نشد. از پشتیبانی بخواهید شماره و وضعیت دریافت پیامک خدماتی را بررسی کند.',
            'content' => 'ملی‌پیامک محتوای پیام را نپذیرفت. از پشتیبانی بخواهید متن الگو و مقادیر جایگزین را بررسی کند.',
            'receipt_format' => 'ساختار رسید ملی‌پیامک قابل تشخیص نیست. این کد قابل استفاده نیست. زمان ارسال و شماره درخواست را به پشتیبانی بدهید تا پاسخ سرویس را بررسی کند.',
            'rate_limit' => 'تعداد ارسال‌ها از حد مجاز سرویس پیامک گذشته است. کمی صبر کنید و سپس کد تازه بگیرید.',
            'tls' => 'اتصال امن به ملی‌پیامک برقرار نشد. از پشتیبانی بخواهید گواهی‌های اتصال سرور را بررسی کند.',
            'dns', 'connection' => 'ارتباط با ملی‌پیامک برقرار نشد. از پشتیبانی بخواهید اتصال سرور به سرویس پیامک را بررسی کند.',
            'timeout', 'service' => 'پاسخ سرویس پیامک به‌موقع دریافت نشد یا سرویس موقتاً در دسترس نیست. پس از پایان زمان انتظار کد تازه بگیرید.',
            'rejected' => 'سرویس پیامک درخواست را نپذیرفت. از پشتیبانی بخواهید گزارش ارسال و الگوی سهمیه را در ملی‌پیامک بررسی کند.',
            'missing_receipt', 'unexpected_response' => 'رسید معتبر ارسال از ملی‌پیامک دریافت نشد. این کد قابل استفاده نیست. شماره درخواست و زمان ارسال را به پشتیبانی بدهید. پس از رفع مشکل، از همین درخواست کد تازه بگیرید.',
            default => 'ارسال کد تأیید نشد. از پشتیبانی بخواهید سابقه ارسال این درخواست را بررسی کند.',
        };
    }

    public function hasUsableChallenge(SalesQuotaApproval $approval, User $manager, string $sessionId): bool
    {
        $phone = $this->access->reviewPhone($manager);
        $otp = $approval->otpFor($manager->id);
        return $this->access->canAct($manager, $approval) && $sessionId !== ''
            && $approval->status === 'pending' && $approval->expires_at?->isFuture()
            && $otp->otp_delivery_status === 'sent' && $otp->otp_challenge_id && $otp->otp_hash
            && $otp->otp_expires_at?->isFuture() && $phone
            && hash_equals((string) $otp->otp_session_hash, $this->sessionHash($sessionId))
            && hash_equals((string) $otp->otp_recipient_hash, $this->recipientHash($phone));
    }

    public function approve(User $manager, string $uuid, string $code, string $sessionId, int $version = 0): SalesQuotaApproval
    {
        return $this->finalizeApproval($manager, $uuid, $version, false, $code, $sessionId);
    }

    public function approveSystem(User $manager, string $uuid, int $version): SalesQuotaApproval
    {
        abort_unless($version > 0, 422);
        return $this->finalizeApproval($manager, $uuid, $version, true, '', '');
    }

    private function finalizeApproval(User $manager, string $uuid, int $version, bool $system, string $code, string $sessionId): SalesQuotaApproval
    {
        if (!$this->access->canApprove($manager) && !$this->access->isExecutive($manager)) abort(403);
        abort_unless($system === $this->access->canApproveSystem($manager), 403);
        $outcome = DB::transaction(function () use ($manager, $uuid, $code, $sessionId, $version, $system) {
            $candidate = $this->access->reviewQueue($manager)->where('uuid', $uuid)->firstOrFail(['requester_id','submit_version']);
            if ($candidate->submit_version) {
                app(InventoryCountFreezeService::class)->fence();
                User::query()->whereKey($candidate->requester_id)->lockForUpdate()->firstOrFail();
            }
            $manager = User::query()->whereKey($manager->id)->lockForUpdate()->firstOrFail();
            abort_unless($system === $this->access->canApproveSystem($manager), 403);
            $guard = app(SalesLimitGuard::class);
            $lockedRules = $guard->lockRules();
            $lookup = $this->access->reviewQueue($manager)->where('uuid', $uuid)->firstOrFail();
            $order = PreinvoiceOrder::query()->whereKey($lookup->preinvoice_order_id)->lockForUpdate()->firstOrFail();
            $approval = SalesQuotaApproval::query()->whereKey($lookup->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->access->canAct($manager, $approval), 403);
            if ($version > 0) abort_unless((int) $approval->version === $version, 409, 'درخواست به‌روز شده است؛ جزئیات را دوباره باز کنید.');
            $rule = $lockedRules?->firstWhere('id', $approval->rule_id);
            abort_unless($rule && $this->access->approverId($rule->settings) === (int) $approval->approver_id, 403);
            abort_unless($approval->status === 'pending' && $approval->expires_at?->isFuture(), 409, 'درخواست دیگر در انتظار تصمیم نیست یا منقضی شده است.');
            $this->assertExceptionsEnabled($rule);

            $this->requireFinalReviewer($approval);
            if ($system) {
                abort_if($approval->executive_id || (int) $approval->approver_id === (int) $manager->id, 403);
            } elseif (($error = $this->verifyOtp($approval, $manager, $code, $sessionId)) !== null) {
                return ['error' => $error];
            }

            $assessment = $this->assessmentForApproval($approval, $order, $rule, true);
            if (!$this->matchesSnapshot($approval, $order, $rule, $assessment)) {
                $this->markStale($approval);
                return ['stale' => true];
            }
            try {
                $this->assertRequestable($assessment['results'], $order, $rule);
            } catch (ValidationException) {
                $this->markStale($approval);
                return ['stale' => true];
            }
            $periodEnd = CarbonImmutable::parse($assessment['period']->ends_at, config('app.timezone'));
            $approvalExpires = CarbonImmutable::now()->addMinutes((int) config('sales-quota.approval_ttl_minutes', 30));
            if ($periodEnd->lessThan($approvalExpires)) $approvalExpires = $periodEnd;

            $decidedAt = now();
            $approval->update([
                'status' => 'approved', 'approved_by' => $manager->id, 'decided_by' => $manager->id, 'decided_at' => $decidedAt,
                'manager_delegate_id' => $this->decisionDelegate($approval, $manager), 'delegate_otp' => null,
                'approval_expires_at' => $approvalExpires, 'approved_items_snapshot' => array_map(fn ($item) => $item + [
                    'approved_quantity' => $item['requested'], 'approved_projected_usage' => $item['used'] + $item['requested'],
                ], $this->snapshot($assessment['results'])),
                'otp_verified_at' => $system ? null : $decidedAt, 'system_approved_at' => $system ? $decidedAt : null,
                'version' => (int) $approval->version + 1,
                'otp_hash' => null, 'otp_session_hash' => null, 'otp_recipient_hash' => null,
                'otp_challenge_id' => null, 'otp_expires_at' => null,
            ]);
            if ($approval->submit_version) {
                app(SalesQuotaSubmission::class)->submit($approval, $manager);
                if ($approval->refresh()->status === 'consumed') {
                    $approval->update(['auto_submitted_at' => now()]);
                }
            }
            $this->notifyDecision($approval, 'approved');
            ActivityLogger::logForActor($manager->id, 'sales_quota_approved', $approval,
                $system ? 'درخواست سهمیه با تأیید سیستمی پذیرفته شد.' : 'درخواست سهمیه با کد پیامکی تأیید شد.',
                ['approver_id' => $manager->id, 'order_id' => $order->id, 'method' => $system ? 'system' : 'otp']);
            return ['approval' => $approval->fresh()];
        }, 3);

        if (!empty($outcome['stale'])) throw ValidationException::withMessages(['request' => 'اطلاعات پیش‌فاکتور یا مصرف سهمیه تغییر کرده است؛ درخواست جدید لازم است.']);
        if (!empty($outcome['error'])) throw ValidationException::withMessages(['otp' => $outcome['error']]);
        return $outcome['approval'];
    }

    /** Return the error so the failed attempt commits under the same request lock. */
    private function verifyOtp(SalesQuotaApproval $approval, User $manager, string $code, string $sessionId): ?string
    {
        if (!$this->hasUsableChallenge($approval, $manager, $sessionId)) {
            return 'کد معتبر نیست یا زمان استفاده از آن به پایان رسیده است. در همین نشست کد تازه‌ای بگیرید.';
        }
        $otp = $approval->otpFor($manager->id);
        $context = $this->challengeContext($approval, (string) $otp->otp_challenge_id, $manager);
        if (hash_equals((string) $otp->otp_hash, $this->otpHash($context, trim($code)))) return null;

        $attempts = (int) $otp->otp_attempts + 1;
        $blocked = $attempts >= (int) config('sales-quota.otp_max_attempts', 5);
        $approval->saveOtpFor($manager->id, ['otp_attempts' => $attempts] + ($blocked ? [
            'otp_hash' => null, 'otp_session_hash' => null, 'otp_recipient_hash' => null,
            'otp_challenge_id' => null, 'otp_expires_at' => null,
        ] : []));
        ActivityLogger::logForActor($manager->id, 'sales_quota_otp_failed', $approval, 'کد واردشده برای تأیید سهمیه نادرست بود.', [
            'approval_id' => $approval->id, 'manager_id' => $manager->id, 'attempts' => $attempts,
        ]);
        return $blocked ? 'پنج تلاش ناموفق انجام شد؛ درخواست قفل شد.' : 'کد یک‌بارمصرف صحیح نیست.';
    }

    public function reject(User $manager, string $uuid, string $reason, int $version = 0): SalesQuotaApproval
    {
        if (!$this->access->canApprove($manager) && !$this->access->isExecutive($manager)) abort(403);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1500) throw ValidationException::withMessages(['reason' => 'دلیل رد باید بین ۵ تا ۱۵۰۰ نویسه باشد.']);

        return DB::transaction(function () use ($manager, $uuid, $reason, $version) {
            $manager = User::query()->whereKey($manager->id)->lockForUpdate()->firstOrFail();
            $guard = app(SalesLimitGuard::class);
            $lockedRules = $guard->lockRules();
            $lookup = $this->access->reviewQueue($manager)->where('uuid', $uuid)->firstOrFail();
            $order = PreinvoiceOrder::query()->whereKey($lookup->preinvoice_order_id)->lockForUpdate()->firstOrFail();
            $approval = SalesQuotaApproval::query()->whereKey($lookup->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->access->canAct($manager, $approval), 403);
            if ($version > 0) abort_unless((int) $approval->version === $version, 409, 'درخواست به‌روز شده است؛ جزئیات را دوباره باز کنید.');
            $rule = $lockedRules?->firstWhere('id', $approval->rule_id);
            abort_unless($rule && $this->access->approverId($rule->settings) === (int) $approval->approver_id, 403);
            abort_unless($approval->status === 'pending' && $approval->expires_at?->isFuture(), 409, 'درخواست دیگر در انتظار تصمیم نیست یا منقضی شده است.');
            $this->assertExceptionsEnabled($rule);
            if (!$this->matchesSnapshot($approval, $order, $rule, $this->assessmentForApproval($approval, $order, $rule, true))) {
                $this->markStale($approval);
                return $approval->fresh();
            }
            $approval->update([
                'status' => 'rejected', 'decided_at' => now(), 'decided_by' => $manager->id,
                'manager_delegate_id' => $this->decisionDelegate($approval, $manager), 'delegate_otp' => null,
                'decision_reason' => $reason, 'version' => (int) $approval->version + 1,
                'otp_hash' => null, 'otp_session_hash' => null, 'otp_recipient_hash' => null,
                'otp_challenge_id' => null, 'otp_expires_at' => null,
            ]);
            $this->notifyDecision($approval, 'rejected');
            ActivityLogger::logForActor($manager->id, 'sales_quota_rejected', $approval, 'درخواست سهمیه رد شد.', ['approver_id' => $manager->id, 'reason' => $reason]);
            return $approval->fresh();
        }, 3);
    }

    public function cancel(User $actor, string $uuid, int $version = 0): SalesQuotaApproval
    {
        abort_unless($this->access->canRequest($actor), 403);
        return DB::transaction(function () use ($actor, $uuid, $version) {
            User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $lookup = SalesQuotaApproval::query()->where('uuid', $uuid)->where('requester_id', $actor->id)->firstOrFail();
            PreinvoiceOrder::query()->whereKey($lookup->preinvoice_order_id)->where('created_by', $actor->id)->lockForUpdate()->firstOrFail();
            $approval = SalesQuotaApproval::query()->whereKey($lookup->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $approval->requester_id === (int) $actor->id, 403);
            if ($version > 0) abort_unless((int) $approval->version === $version, 409, 'درخواست به‌روز شده است؛ وضعیت را دوباره بررسی کنید.');
            abort_unless(in_array($approval->status, ['pending', 'approved'], true), 409, 'این درخواست دیگر قابل لغو نیست.');
            $approval->update([
                'status' => 'cancelled', 'decided_at' => now(), 'cancelled_by' => $actor->id,
                'delegate_otp' => null,
                'version' => (int) $approval->version + 1,
                'otp_hash' => null, 'otp_session_hash' => null, 'otp_recipient_hash' => null,
                'otp_challenge_id' => null, 'otp_expires_at' => null,
            ]);
            ActivityLogger::log('sales_quota_cancelled', $approval, 'فروشنده درخواست سهمیه را لغو کرد.', ['requester_id' => $actor->id]);
            return $approval->fresh();
        }, 3);
    }

    public function statusForSeller(User $actor, string $draftUuid): ?SalesQuotaApproval
    {
        abort_unless($this->access->canRequest($actor), 403);
        $order = PreinvoiceOrder::query()->where('uuid', $draftUuid)->where('created_by', $actor->id)->firstOrFail();
        $approval = SalesQuotaApproval::query()->where('requester_id', $actor->id)
            ->where('preinvoice_order_id', $order->id)->orderByDesc('id')->first();
        if (!$approval) return null;
        return $this->sellerStatus($approval, $actor, $order);
    }

    private function sellerStatus(SalesQuotaApproval $approval, User $actor, PreinvoiceOrder $order): SalesQuotaApproval
    {
        $status = $this->displayStatus($approval);
        $approval->setAttribute('display_status', $status);
        // A stored pending row can be unavailable to the manager. Do not change it during a status read.
        if ($status === 'stale' && !$this->access->usesAllSellersScope()) {
            $rule = WarehouseSalesLimitRule::query()->whereKey($approval->rule_id)->whereNotNull('enabled_at')
                ->whereNull('archived_at')->first(['id', 'settings']);
            if ($rule && !empty($rule->settings['override_enabled'])) {
                $manager = $this->access->assignedApprover($rule->settings);
                if ($manager && !$this->access->covers($manager, (int) $actor->id, (int) $order->seller_id)) {
                    $approval->setAttribute('review_blocker', 'team');
                }
            }
        }
        return $approval;
    }

    public function displayStatus(SalesQuotaApproval $approval): string
    {
        if ($approval->status === 'pending' && !$approval->expires_at?->isFuture()) return 'expired';
        if ($approval->status === 'approved' && !$approval->approval_expires_at?->isFuture()) return 'expired';
        if (!in_array($approval->status, ['pending', 'approved'], true)) return $approval->status;

        $rule = WarehouseSalesLimitRule::query()->find($approval->rule_id, ['id','version','settings','enabled_at','archived_at']);
        $order = PreinvoiceOrder::query()->find($approval->preinvoice_order_id);
        if (!$rule || !$order || !$rule->enabled_at || $rule->archived_at
            || (int) $rule->version !== (int) $approval->rule_version
            || empty($rule->settings['override_enabled'])
            || $this->access->approverId($rule->settings) !== (int) $approval->approver_id
            || !WeeklySalesQuotaPeriod::hasStarted($rule->settings)) return 'stale';

        try {
            $assessment = $this->assessmentForApproval($approval, $order, $rule, false);
            return $this->matchesSnapshot($approval, $order, $rule, $assessment) ? $approval->status : 'stale';
        } catch (ValidationException) {
            return 'stale';
        }
    }

    public function inbox(User $manager, array|string $filters = []): LengthAwarePaginator
    {
        abort_unless($this->access->canApprove($manager) || $this->access->isExecutive($manager), 403);
        $requestFilters = [
            'status' => request()->query('quota_status', request()->filled('quota_request') ? 'all' : (is_string($filters) ? $filters : 'pending')),
            'seller_id' => request()->query('quota_seller'),
            'from' => request()->query('quota_from'),
            'to' => request()->query('quota_to'),
            'q' => request()->query('quota_q'),
        ];
        $filters = array_merge($requestFilters, is_array($filters) ? $filters : []);
        $status = (string) ($filters['status'] ?? 'pending');
        $scope = $status !== 'pending' && !$this->access->isExecutive($manager)
            ? $this->access->assignedRequests($manager) : $this->access->reviewQueue($manager);
        $query = $scope->with([
            'requester:id,name', 'seller:id,name', 'order:id,uuid,customer_id',
            'customer:id,first_name,last_name,company_name',
        ]);
        if ($status === 'expired') {
            $query->where(fn ($q) => $q->where('status', 'expired')
                ->orWhere(fn ($p) => $p->where('status','pending')->where('expires_at','<=', now()))
                ->orWhere(fn ($a) => $a->where('status','approved')->where('approval_expires_at','<=', now())));
        } elseif ($status === 'approved') {
            $query->where('status', 'approved')->where('approval_expires_at', '>', now());
        } elseif (in_array($status, ['rejected','cancelled','consumed'], true)) {
            $query->where('status', $status);
        }
        if (!empty($filters['seller_id'])) $query->whereRaw('COALESCE(seller_id, requester_id) = ?', [(int) $filters['seller_id']]);
        if (!empty($filters['from'])) {
            $from = \App\Support\JalaliDate::toGregorianDate((string) $filters['from']);
            if ($from) $query->where('requested_at', '>=', CarbonImmutable::parse($from, config('app.timezone'))->startOfDay());
        }
        if (!empty($filters['to'])) {
            $to = \App\Support\JalaliDate::toGregorianDate((string) $filters['to']);
            if ($to) $query->where('requested_at', '<=', CarbonImmutable::parse($to, config('app.timezone'))->endOfDay());
        }
        $search = \App\Support\PhoneNormalizer::normalizeDigits(trim((string) ($filters['q'] ?? '')));
        if ($search !== '') {
            $query->where(function ($sub) use ($search) {
                $sub->where('preinvoice_uuid', 'like', '%'.$search.'%')
                    ->orWhere('uuid', 'like', '%'.$search.'%')
                    ->orWhereHas('requester', fn ($user) => $user->withoutArchived()->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas('seller', fn ($user) => $user->withoutArchived()->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas('customer', fn ($customer) => $customer->where('first_name', 'like', '%'.$search.'%')->orWhere('last_name', 'like', '%'.$search.'%')->orWhere('company_name', 'like', '%'.$search.'%'));
                if (ctype_digit($search)) {
                    $sub->orWhere('id', (int) $search)->orWhere('customer_id', (int) $search);
                }
            });
        }
        // Scope and search first, then classify before pagination so no stale row takes a pending slot.
        $stale = [];
        if (in_array($status, ['pending', 'stale', 'all'], true)) {
            [$live, $stale] = $this->pendingIds($query);
            if ($status === 'pending') {
                $query->where('status', 'pending')->where('expires_at', '>', now())->whereIntegerInRaw('id', $live);
            } elseif ($status === 'stale') {
                $query->where(fn ($q) => $q->where('status', 'stale')
                    ->orWhere(fn ($p) => $p->where('status', 'pending')->where('expires_at', '>', now())->whereIntegerInRaw('id', $stale)));
            } elseif ($live) {
                $query->orderByRaw("CASE WHEN status = 'pending' AND id IN (".implode(',', $live).") THEN 0 ELSE 1 END");
            }
        }
        $page = $query->orderByDesc('requested_at')->orderByDesc('id')->paginate(20)->withQueryString();
        $stale = array_flip($stale);
        $page->getCollection()->each(function ($item) use ($stale) {
            $expired = ($item->status === 'pending' && !$item->expires_at?->isFuture())
                || ($item->status === 'approved' && !$item->approval_expires_at?->isFuture());
            $current = $item->status === 'pending' && isset($stale[$item->id]) ? 'stale' : $item->status;
            $item->setAttribute('display_status', $expired ? 'expired' : $current);
        });
        return $page;
    }

    /** Persistently invalidate requests after a saved draft change; price/description-only edits keep the request valid. */
    public function invalidateForChangedOrder(PreinvoiceOrder $order): int
    {
        if (!Schema::hasTable('warehouse_sales_limit_approvals')) return 0;
        $changed = 0;
        $approvals = SalesQuotaApproval::query()->where('preinvoice_order_id', $order->id)
            ->whereIn('status', ['pending', 'approved'])->lockForUpdate()->get();
        if ($approvals->isEmpty()) return 0;
        $saved = SalesQuotaDocument::saved($order);
        $documentVersion = SalesQuotaDocument::version($order, $saved);
        foreach ($approvals as $approval) {
            $deadline = $approval->status === 'pending' ? $approval->expires_at : $approval->approval_expires_at;
            if (!$deadline?->isFuture()) {
                $this->markExpired($approval);
                $changed++;
                continue;
            }

            // Older requests stored a timestamp here. Use their immutable snapshot for comparison.
            $same = strlen((string) $approval->document_version) === 64
                ? hash_equals((string) $approval->document_version, $documentVersion)
                : ((int) $approval->requester_id === (int) $order->created_by
                    && (int) $approval->customer_id === (int) $order->customer_id
                    && (int) ($approval->seller_id ?: $approval->requester_id) === (int) ($order->seller_id ?: $order->created_by)
                    && SalesQuotaDocument::canonical($approval->document_snapshot ?? []) === $saved);
            if (!$same || !SalesQuotaDocument::editableStage($order)) {
                $this->markStale($approval);
                $changed++;
            }
        }
        return $changed;
    }

    /** Called under the rule lock. Close previous versions before they can appear in the inbox again. */
    public function invalidateForRuleRevision(WarehouseSalesLimitRule $rule): void
    {
        if (!Schema::hasTable('warehouse_sales_limit_approvals')) return;
        SalesQuotaApproval::query()->where('rule_id', $rule->id)->where('rule_version', '!=', $rule->version)
            ->whereIn('status', ['pending', 'approved'])
            ->select(['id', 'preinvoice_order_id', 'status', 'version', 'expires_at', 'approval_expires_at'])
            ->lockForUpdate()->chunkById(100, function ($rows) {
                foreach ($rows as $approval) {
                    $deadline = $approval->status === 'pending' ? $approval->expires_at : $approval->approval_expires_at;
                    if ($deadline?->isFuture()) {
                        $this->markStale($approval);
                    } else {
                        $this->markExpired($approval);
                    }
                }
            });
    }

    public function pendingCount(User $manager): int
    {
        if (!Schema::hasTable('warehouse_sales_limit_approvals') || (!$this->access->canApprove($manager) && !$this->access->isExecutive($manager))) return 0;
        [$live] = $this->pendingIds($this->access->reviewQueue($manager));
        return count($live);
    }

    /** @return array{list<int>, list<int>} Live and stale IDs within the manager's authorized query. */
    private function pendingIds(Builder $scope): array
    {
        $review = app(SalesQuotaPendingReview::class);
        $live = $stale = [];
        (clone $scope)->withoutEagerLoads()->where('status', 'pending')->where('expires_at', '>', now())
            ->select(['id', 'preinvoice_order_id', 'rule_id', 'rule_version', 'period_id', 'requester_id', 'approver_id',
                'customer_id', 'fingerprint', 'document_version', 'document_snapshot', 'items_snapshot'])
            ->chunkById(100, function ($requests) use ($review, &$live, &$stale) {
                $remaining = array_fill_keys($requests->modelKeys(), true);
                foreach ($review->assessments($requests) as [$approval, $order, $rule, $assessment, $lines]) {
                    if ($this->matchesAssessment($approval, $order, $rule, $assessment, $lines)) {
                        $live[] = (int) $approval->id;
                        unset($remaining[$approval->id]);
                    }
                }
                foreach ($remaining as $id => $_) $stale[] = (int) $id;
            });
        return [$live, $stale];
    }

    public function expire(): int
    {
        if (!Schema::hasTable('warehouse_sales_limit_approvals')) return 0;
        SalesQuotaApproval::where('status', 'pending')->whereNotNull('otp_challenge_id')->where('otp_expires_at', '<=', now())
            ->update(['otp_challenge_id' => null, 'otp_hash' => null, 'otp_session_hash' => null,
                'otp_recipient_hash' => null, 'otp_expires_at' => null, 'updated_at' => now()]);
        $closed = 0;
        SalesQuotaApproval::query()->whereIn('status', ['pending', 'approved'])->orderBy('id')->chunkById(100, function ($rows) use (&$closed) {
            foreach ($rows as $row) {
                $changed = DB::transaction(function () use ($row) {
                    $approval = SalesQuotaApproval::query()->whereKey($row->id)->lockForUpdate()->first();
                    if (!$approval || !in_array($approval->status, ['pending', 'approved'], true)) return false;
                    if (($approval->status === 'pending' && !$approval->expires_at?->isFuture())
                        || ($approval->status === 'approved' && !$approval->approval_expires_at?->isFuture())) {
                        $this->markExpired($approval);
                        return true;
                    }
                    if ($this->displayStatus($approval) === 'stale') {
                        $this->markStale($approval);
                        return true;
                    }
                    $delegate = $approval->delegate_otp;
                    if (isset($delegate['otp_expires_at']) && $delegate['otp_expires_at'] <= now()->timestamp) {
                        // Keep the send/attempt limits, discard expired verification material.
                        $approval->update(['delegate_otp' => array_intersect_key($delegate, array_flip([
                            'user_id', 'otp_attempts', 'otp_last_sent_at', 'otp_send_count', 'otp_delivery_status',
                        ]))]);
                    }
                    return false;
                }, 3);
                if ($changed) $closed++;
            }
        });
        return $closed;
    }

    /** Called by SalesLimitGuard inside the official submission transaction. */
    public function consumeForSubmission(PreinvoiceOrder $order, WarehouseSalesLimitRule $rule, array $assessment): bool
    {
        if (!collect($assessment['results'])->contains(fn ($row) => in_array($row['result'], ['approval_required','absolute_limit'], true))) return true;
        if (empty($rule->settings['override_enabled']) || $this->access->approverId($rule->settings) <= 0) return false;

        $approval = SalesQuotaApproval::query()->where('preinvoice_order_id', $order->id)
            ->where('requester_id', $order->created_by)->where('rule_id', $rule->id)
            ->where('status', 'approved')->orderByDesc('id')->lockForUpdate()->first();
        if (!$approval || !$approval->approval_expires_at?->isFuture()) return false;

        $special = in_array('absolute_limit', array_column($assessment['results'], 'result'), true);
        if ($approval->requiresExecutive() !== $special || (bool) $approval->executive_id !== $special) return false;
        if ($special) {
            $executive = User::query()->activeErpUsers()->find($approval->executive_id);
            if (!$executive || !$this->access->canAct($executive, $approval)) return false;
        }
        $approver = User::query()->whereKey($approval->approver_id)->first();
        $requester = User::find($approval->requester_id);
        if (!$requester || !$this->access->canRequest($requester)
            || (int) $approval->requester_id !== (int) $order->created_by
            || (int) $approval->customer_id !== (int) $order->customer_id
            || $this->access->approverId($rule->settings) !== (int) $approval->approver_id
            || (int) $approval->approved_by !== $approval->currentReviewerId()
            || (int) $approval->decided_by !== $approval->currentReviewerId()
            || !$approval->hasVerifiedDecision()
            || !$approver || !$this->access->canReviewRequest($approver, $approval)
            || (int) $approval->period_id !== (int) $assessment['period']->id
            || (int) $approval->rule_version !== (int) $rule->version
            || !hash_equals((string) $approval->fingerprint, $this->fingerprint($order, $rule, $assessment))
            || !$this->snapshotMatchesCurrent($approval->approved_items_snapshot ?? [], $assessment['results'])) {
            return false;
        }

        $approval->update(['status' => 'consumed', 'consumed_at' => now(), 'version' => (int) $approval->version + 1, 'updated_at' => now()]);
        ActivityLogger::log('sales_quota_consumed', $approval, 'مجوز سهمیه هنگام ثبت رسمی پیش‌فاکتور مصرف شد.', ['order_id' => $order->id]);
        return true;
    }

    private function weeklyRule($rules): WarehouseSalesLimitRule
    {
        $weekly = $rules?->filter(fn ($item) => WeeklySalesQuotaPeriod::isWeekly($item->settings))->values() ?? collect();
        if ($weekly->count() !== 1) throw ValidationException::withMessages(['request' => $weekly->isEmpty()
            ? 'قانون عمومی سهمیه هفتگی فعال نیست.' : 'بیش از یک قانون عمومی هفتگی فعال است؛ ابتدا تعارض قوانین را برطرف کنید.']);
        return $weekly->first();
    }

    private function assertExceptionsEnabled(WarehouseSalesLimitRule $rule): void
    {
        $settings = $rule->settings ?? [];
        $validPolicy = ($settings['scope'] ?? null) === 'customer'
            && ($settings['allocation'] ?? null) === 'each'
            && ($settings['mode'] ?? null) === 'percent'
            && ($settings['period'] ?? null) === 'week'
            && ($settings['stock_basis'] ?? null) === 'weekly_snapshot'
            && (int) ($settings['percent_bps'] ?? 0) === WeeklySalesQuotaPeriod::NORMAL_BPS
            && (int) ($settings['override_percent_bps'] ?? 0) === WeeklySalesQuotaPeriod::ABSOLUTE_BPS;
        if (empty($settings['override_enabled']) || !$this->access->assignedApprover($settings)) {
            throw ValidationException::withMessages(['request' => 'امکان تأیید افزایش سهمیه فعال نیست. تعداد را به سهمیه عادی کاهش دهید یا از مسئول فروش بخواهید تنظیمات و دسترسی مدیر تأییدکننده را بررسی کند.']);
        }
        if (!$validPolicy) {
            throw ValidationException::withMessages(['request' => 'قانون هفتگی باید با سیاست مشتری/تنوع مستقل، ۳۰٪ عادی و سقف اختیار مدیر فروش ۵۰٪ پیکربندی شده باشد.']);
        }
    }

    private function assertRequestable(array $results, ?PreinvoiceOrder $order = null, ?WarehouseSalesLimitRule $rule = null): void
    {
        // No approval can substitute for physical inventory, including mixed requests.
        foreach ($results as $row) {
            if (($row['result'] ?? null) === 'stock') {
                $name = SalesLimitGuard::displayItemName($row);
                throw ValidationException::withMessages(['request' =>
                    'موجودی قابل رزرو برای «'.$name.'» کافی نیست؛ درخواست استثنا نمی‌تواند کمبود موجودی را نادیده بگیرد.']);
            }

        }

        if (in_array('absolute_limit', array_column($results, 'result'), true)) {
            if (!$order || !$rule || !$this->access->executiveFor((int) $order->created_by, (int) $order->seller_id, $this->access->approverId($rule->settings))) {
                $name = SalesLimitGuard::displayItemName(collect($results)->firstWhere('result', 'absolute_limit'));
                throw ValidationException::withMessages(['request' => 'برای «'.$name.'» فروش بیش از ۵۰٪ به تأیید مدیر اجرایی نیاز دارد. ارجاع برای این سفارش در دسترس نیست.']);
            }
            return;
        }
        if (!$results || !collect($results)->contains(fn ($row) => ($row['result'] ?? null) === 'approval_required')) {
            throw ValidationException::withMessages(['request' => 'این پیش‌فاکتور از سهمیه عادی عبور نکرده است و نیازی به درخواست استثنا ندارد.']);
        }
    }

    private function fingerprint(PreinvoiceOrder $order, WarehouseSalesLimitRule $rule, array $assessment, ?array $lines = null): string
    {
        $lines ??= SalesQuotaDocument::saved($order);
        return hash('sha256', json_encode([
            'purpose' => 'sales_quota_override_v1',
            'order_id' => (int) $order->id,
            'order_uuid' => (string) $order->uuid,
            'creator_id' => (int) $order->created_by,
            'customer_id' => (int) $order->customer_id,
            'seller_id' => (int) ($order->seller_id ?: $order->created_by),
            'rule_id' => (int) $rule->id,
            'rule_version' => (int) $rule->version,
            'period_id' => (int) $assessment['period']->id,
            'lines' => $lines,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function documentSnapshot(PreinvoiceOrder $order): array
    {
        return DB::table('preinvoice_order_items as l')
            ->leftJoin('products as p', 'p.id', '=', 'l.product_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'l.variant_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'l.source_warehouse_id')
            ->where('l.preinvoice_order_id', $order->id)
            ->orderBy('l.id')
            ->get([
                'l.product_id', 'p.name as product', 'l.variant_id', 'v.variant_name as variant',
                'v.variant_code as code', 'l.source_warehouse_id', 'w.name as warehouse', 'l.quantity',
            ])->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'product' => (string) ($row->product ?? 'کالای حذف‌شده'),
                'variant_id' => $row->variant_id === null ? null : (int) $row->variant_id,
                'variant' => (string) ($row->variant ?? 'بدون تنوع'),
                'code' => (string) ($row->code ?? ''),
                'source_warehouse_id' => $row->source_warehouse_id === null ? null : (int) $row->source_warehouse_id,
                'warehouse' => (string) ($row->warehouse ?? 'انبار مرکزی'),
                'quantity' => (int) $row->quantity,
            ])->values()->all();
    }

    private function snapshot(array $results): array
    {
        return collect($results)->sortBy('key')->map(fn ($row) => [
            'key' => (string) $row['key'], 'product_id' => (int) $row['product_id'], 'variant_id' => (int) $row['variant_id'],
            'product' => (string) $row['product'], 'variant' => (string) $row['variant'], 'code' => (string) $row['code'],
            'base_quantity' => (int) $row['base_quantity'], 'available_stock' => (int) $row['available_stock'],
            'low_stock_exempt' => (bool) ($row['low_stock_exempt'] ?? false),
            'used' => (int) $row['used'], 'requested' => (int) $row['requested'],
            'normal_available' => (int) $row['normal_available'], 'absolute_available' => (int) $row['absolute_available'],
            'normal_cap' => (int) $row['normal_cap'], 'absolute_cap' => (int) $row['absolute_cap'],
            'normal_remaining' => (int) $row['normal_remaining'], 'absolute_remaining' => (int) $row['absolute_remaining'],
            'result' => (string) $row['result'],
        ])->values()->all();
    }

    private function matchesSnapshot(SalesQuotaApproval $approval, PreinvoiceOrder $order, WarehouseSalesLimitRule $rule, array $assessment, ?array $lines = null): bool
    {
        $manager = $this->access->assignedApprover($rule->settings);
        if (!$manager || !$this->access->canReviewRequest($manager, $approval)) return false;
        if ($approval->executive_id) {
            $executive = $this->access->executiveFor((int) $order->created_by, (int) $order->seller_id, (int) $manager->id);
            if (!$executive || !$this->access->canAct($executive, $approval)) return false;
        }
        $requester = User::find($approval->requester_id);
        if (!$requester || !$this->access->canRequest($requester)) return false;
        if (!SalesQuotaDocument::editableStage($order)
            || $order->external_order_id || $order->invoice()->exists()) return false;
        $lines ??= $assessment['proposed_lines'] ?? null;
        if (SalesQuotaDocument::proposal($approval) !== null
            && !hash_equals((string) $approval->document_version, SalesQuotaDocument::version($order, SalesQuotaDocument::saved($order)))) return false;
        return $this->matchesAssessment($approval, $order, $rule, $assessment, $lines);
    }

    private function matchesAssessment(SalesQuotaApproval $approval, PreinvoiceOrder $order, WarehouseSalesLimitRule $rule, array $assessment, ?array $lines): bool
    {
        if ((int) $approval->requester_id !== (int) $order->created_by || (int) $approval->customer_id !== (int) $order->customer_id) return false;
        if (!$assessment['period'] || (int) $approval->period_id !== (int) $assessment['period']->id
            || (int) $approval->rule_version !== (int) $rule->version
            || empty($rule->settings['override_enabled'])
            || $this->access->approverId($rule->settings) !== (int) $approval->approver_id
            || !hash_equals((string) $approval->fingerprint, $this->fingerprint($order, $rule, $assessment, $lines))) return false;
        return $this->snapshotMatchesCurrent($approval->items_snapshot ?? [], $assessment['results']);
    }

    private function snapshotMatchesCurrent(array $snapshot, array $results): bool
    {
        $current = $this->snapshot($results);
        if (count($snapshot) !== count($current)) return false;
        $fields = [
            'key', 'base_quantity', 'used', 'requested',
            'normal_cap', 'absolute_cap',
            'normal_remaining', 'absolute_remaining', 'result',
        ];
        foreach ($current as $index => $row) {
            $old = $snapshot[$index] ?? null;
            if (!$old) return false;
            if (($old['low_stock_exempt'] ?? false) !== $row['low_stock_exempt']) return false;
            if (isset($old['approved_quantity']) && (int) $old['approved_quantity'] !== $row['requested']) return false;
            if (isset($old['approved_projected_usage'])
                && $row['used'] + $row['requested'] > (int) $old['approved_projected_usage']) return false;
            // For an exempt line only the physical availability matters, rechecked in result.
            $compare = $row['low_stock_exempt'] ? ['key', 'base_quantity', 'used', 'requested', 'result'] : $fields;
            foreach ($compare as $field) {
                if ((string) ($old[$field] ?? '') !== (string) ($row[$field] ?? '')) return false;
            }
        }
        return true;
    }

    private function markExpired(SalesQuotaApproval $approval): void
    {
        $approval->update([
            'status' => 'expired', 'version' => (int) $approval->version + 1,
            'delegate_otp' => null,
            'otp_hash' => null, 'otp_session_hash' => null, 'otp_recipient_hash' => null,
            'otp_challenge_id' => null, 'otp_expires_at' => null,
        ]);
        ActivityLogger::log('sales_quota_expired', $approval, 'مهلت درخواست یا مجوز سهمیه پایان یافت.', ['order_id' => $approval->preinvoice_order_id]);
    }

    private function markStale(SalesQuotaApproval $approval): void
    {
        $approval->update([
            'status' => 'stale', 'version' => (int) $approval->version + 1, 'updated_at' => now(),
            'delegate_otp' => null,
            'otp_hash' => null, 'otp_session_hash' => null, 'otp_recipient_hash' => null,
            'otp_challenge_id' => null, 'otp_expires_at' => null,
        ]);
        ActivityLogger::log('sales_quota_stale', $approval, 'اطلاعات مؤثر سند، مجوز یا سهمیه تغییر کرد.', ['order_id' => $approval->preinvoice_order_id]);
    }

    private function notifyDecision(SalesQuotaApproval $approval, string $decision): void
    {
        $title = $decision === 'approved' ? 'درخواست سهمیه تأیید شد' : 'درخواست سهمیه رد شد';
        $number = (string) ($approval->preinvoice_uuid ?: $approval->order?->uuid ?: '—');
        $message = $decision === 'approved'
            ? 'درخواست سهمیه پیش‌فاکتور '.$number.' تأیید شد. همان پیش‌فاکتور را ثبت نهایی کنید.'
            : 'درخواست سهمیه پیش‌فاکتور '.$number.' رد شد؛ دلیل رد را در صفحه پیش‌فاکتور ببینید.';
        if ($approval->auto_submitted_at) {
            $message = 'سهمیه پیش‌فاکتور '.$number.' تأیید و سفارش به صف مدیر فروش ارسال شد.';
        }
        $this->notifications->notifyUserAfterCommit(
            (int) $approval->requester_id, 'sales_quota_'.$decision, $title, $message,
            route($approval->auto_submitted_at ? 'preinvoice.my.show' : 'preinvoice.draft.edit', $approval->preinvoice_uuid, false),
            ['level' => $decision === 'approved' ? 'success' : 'danger', 'priority' => 'important',
                'notifiable_type' => SalesQuotaApproval::class, 'notifiable_id' => $approval->id,
                'unique_key' => 'sales_quota_decision:'.$approval->uuid.':'.$decision]
        );
        $this->outbox->stage($approval, 'decision_'.$decision, (int) $approval->requester_id);
    }

    private function challengeContext(SalesQuotaApproval $approval, string $challenge, User $reviewer): string
    {
        return implode('|', [$challenge, $approval->uuid, $approval->version, $approval->fingerprint,
            $reviewer->id, $approval->rule_version, $approval->period_id]);
    }

    private function otpHash(string $challenge, string $code): string
    {
        return hash_hmac('sha256', $challenge.'|'.$code, (string) config('app.key').'|sales_quota_override|otp');
    }

    private function sessionHash(string $sessionId): string
    {
        return hash_hmac('sha256', $sessionId, (string) config('app.key').'|sales_quota_override|session');
    }

    private function recipientHash(string $phone): string
    {
        return hash_hmac('sha256', $phone, (string) config('app.key').'|sales_quota_override|recipient');
    }
}
