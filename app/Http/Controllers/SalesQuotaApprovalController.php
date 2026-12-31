<?php

namespace App\Http\Controllers;

use App\Models\SalesQuotaApproval;
use App\Models\ActivityLog;
use App\Models\WarehouseSalesLimitRule;
use App\Services\SalesQuotaAccess;
use App\Services\SalesQuotaApprovalService;
use App\Services\SalesQuotaOutboxService;
use App\Services\SalesQuotaDocument;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Arr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesQuotaApprovalController extends Controller
{
    private function documentRules(): array
    {
        return [
            // ERP document numbers can start with zero.
            'draft_uuid' => ['required', 'string', 'max:64'],
            'customer_id' => ['required_with:products', 'integer', 'min:1'],
            'products' => ['sometimes', 'array', 'list', 'min:1', 'max:3000'],
            'products.*' => ['array:id,variety_id,source_warehouse_id,quantity'],
            'products.*.id' => ['required', 'integer', 'min:1'],
            'products.*.variety_id' => ['required', 'integer', 'min:1'],
            'products.*.source_warehouse_id' => ['nullable', 'integer', 'min:0'],
            'products.*.quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
    }

    public function preview(Request $request, SalesQuotaApprovalService $service): JsonResponse
    {
        $data = $request->validate($this->documentRules());
        return $this->json([
            'ok' => true, 'draft_uuid' => $data['draft_uuid'], 'server_time' => now()->toIso8601String(),
        ] + $service->preview($request->user(), $data));
    }

    public function request(Request $request, SalesQuotaApprovalService $service): JsonResponse
    {
        $data = $request->validate($this->documentRules() + [
            'document_version' => ['required_with:products', 'string', 'size:64'],
            'reason' => ['required', 'string', 'min:5', 'max:1500'],
            'request_key' => ['required', 'uuid'],
            'auto_submit' => ['sometimes', 'boolean'],
        ]);
        $approval = $service->request($request->user(), $data['draft_uuid'], $data['reason'], $data['request_key'],
            Arr::only($data, ['products', 'customer_id', 'document_version', 'auto_submit']));
        return $this->sellerResponse($approval, $approval->wasRecentlyCreated);
    }

    public function status(Request $request, string $draftUuid, SalesQuotaApprovalService $service): JsonResponse
    {
        $approval = $service->statusForSeller($request->user(), $draftUuid);
        if (!$approval) return $this->json([
            'ok' => true, 'request_id' => null, 'version' => 0,
            'server_time' => now()->toIso8601String(), 'status' => 'none',
            'message' => 'برای این پیش‌فاکتور درخواست سهمیه‌ای ثبت نشده است.',
        ]);

        return $this->sellerResponse($approval);
    }

    private function sellerResponse(SalesQuotaApproval $approval, bool $created = false): JsonResponse
    {
        $proposal = SalesQuotaDocument::proposal($approval);
        $status = (string) ($approval->display_status ?? $approval->status);
        $blocker = $approval->review_blocker ?? null;
        $message = $created ? 'درخواست سهمیه برای مدیر فروش ارسال شد.' : $this->statusMessage($status);
        if ($status === 'pending' && $approval->executive_id) $message = 'در انتظار تصمیم مهندس دست‌آموز.';
        return $this->json([
            'ok' => true,
            'request_id' => (int) $approval->id,
            'uuid' => $approval->uuid,
            'version' => (int) $approval->version,
            'server_time' => now()->toIso8601String(),
            'status' => $status,
            'review_blocker' => $blocker,
            'requires_executive' => $approval->requiresExecutive(),
            'stage' => $approval->executive_id ? 'executive' : 'manager',
            'submitted_to_manager' => $status === 'consumed' && $approval->auto_submitted_at
                && $approval->order && !SalesQuotaDocument::editableStage($approval->order),
            'reason' => $approval->reason,
            'can_cancel' => $status !== 'expired' && in_array($approval->status, ['pending', 'approved'], true),
            'proposed_only' => $proposal !== null,
            'proposed_lines' => array_map(fn ($line) => [
                'id' => $line['product_id'], 'variety_id' => $line['variant_id'],
                'source_warehouse_id' => $line['source_warehouse_id'], 'quantity' => $line['quantity'],
            ], $proposal ?? []),
            'decision_reason' => $approval->decision_reason,
            'approval_expires_at' => $approval->approval_expires_at?->toIso8601String(),
            'expires_at' => $approval->expires_at?->toIso8601String(),
            'message' => $blocker === 'team' ? SalesQuotaApprovalService::TEAM_GUIDANCE : $message,
        ]);
    }

    public function cancel(Request $request, string $uuid, SalesQuotaApprovalService $service): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $approval = $service->cancel($request->user(), $uuid, (int) $data['version']);
        return $this->json([
            'ok' => true, 'request_id' => (int) $approval->id, 'uuid' => $approval->uuid,
            'version' => (int) $approval->version, 'status' => $approval->status,
            'server_time' => now()->toIso8601String(), 'message' => 'درخواست سهمیه لغو شد.',
        ]);
    }

    public function pendingCount(Request $request, SalesQuotaAccess $access, SalesQuotaApprovalService $service): JsonResponse
    {
        abort_unless($access->canApprove($request->user()) || $access->isExecutive($request->user()), 403);
        return $this->json(['ok' => true, 'count' => $service->pendingCount($request->user()), 'server_time' => now()->toIso8601String()]);
    }

    public function show(Request $request, string $uuid, SalesQuotaAccess $access, SalesQuotaApprovalService $service)
    {
        abort_unless($access->canApprove($request->user()), 403);
        $approval = $access->assignedRequests($request->user())->with([
            'requester:id,name', 'seller:id,name', 'approver:id,name', 'decidedBy:id,name', 'order:id,uuid,customer_id,created_by,draft_token,seller_id,status,external_order_id,total_price',
            'customer:id,first_name,last_name,company_name',
        ])->where('uuid', $uuid)->firstOrFail();

        $displayStatus = $service->displayStatus($approval);
        $period = DB::table('warehouse_sales_limit_periods')->where('id', $approval->period_id)->first([
            'id', 'week_start', 'starts_at', 'ends_at', 'status', 'captured_at', 'capture_reason',
        ]);

        // Pending details use the same read-only live assessment as the approval guard.
        // Historical states continue to display the immutable request snapshot.
        $quotaItems = collect($approval->items_snapshot ?? []);
        $liveAssessment = false;
        if ($displayStatus === 'pending' && $approval->order) {
            $rule = WarehouseSalesLimitRule::query()->find($approval->rule_id, ['id','version','settings','enabled_at','archived_at']);
            if ($rule) {
                try {
                    $assessment = $service->assessmentForApproval($approval, $approval->order, $rule, false);
                    if ($assessment['period'] && (int) $assessment['period']->id === (int) $approval->period_id) {
                        $quotaItems = collect($assessment['results']);
                        $liveAssessment = true;
                    }
                } catch (\Throwable) {
                    // The stored request snapshot remains available for read-only review.
                }
            }
        }

        $deliveries = DB::table('warehouse_sales_quota_outbox')->where('approval_id', $approval->id)->orderBy('id')->get([
            'id', 'event_type', 'status', 'attempts', 'sent_at', 'last_error', 'created_at',
        ]);
        $history = ActivityLog::query()->with('user:id,name')
            ->where('subject_type', SalesQuotaApproval::class)
            ->where('subject_id', $approval->id)
            ->orderByDesc('occurred_at')
            ->limit(30)
            ->get(['id', 'user_id', 'action', 'description', 'occurred_at'])
            ->reverse()->values();

        $systemApproval = $displayStatus === 'pending' && !$approval->requiresExecutive()
            && !$approval->executive_id && $access->canApproveSystem($request->user());
        $otpSent = !$systemApproval && $displayStatus === 'pending'
            && $service->hasUsableChallenge($approval, $request->user(), (string) $request->session()->getId());

        return response()->view('commercial.sales-activity.quota-request-detail', compact(
            'approval', 'displayStatus', 'deliveries', 'period', 'quotaItems', 'liveAssessment', 'otpSent', 'systemApproval', 'history'
        ))->header('Cache-Control', 'private, no-store');
    }

    public function sendOtp(Request $request, string $uuid, SalesQuotaApprovalService $service): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $version = $service->sendOtp($request->user(), $uuid, (string) $request->session()->getId(), (int) $data['version']);
        return $this->json([
            'ok' => true, 'version' => $version, 'server_time' => now()->toIso8601String(),
            'message' => 'کد یک‌بارمصرف به شماره همراه ثبت‌شدهٔ شما ارسال شد.',
        ]);
    }

    public function approve(Request $request, string $uuid, SalesQuotaApprovalService $service): JsonResponse
    {
        // A form validation redirect must never flash the OTP as old input.
        $code = $request->input('code');
        unset($request['code']);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'system_approve' => ['sometimes', 'boolean'],
        ]);
        if ($request->boolean('system_approve')) {
            $approval = $service->approveSystem($request->user(), $uuid, (int) $data['version']);
        } else {
            $otp = validator(['code' => is_string($code) ? PhoneNormalizer::normalizeDigits(trim($code)) : null], [
                'code' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
            ], ['code.*' => 'کد شش‌رقمی پیامک‌شده را وارد کنید.'])->validate();
            $approval = $service->approve($request->user(), $uuid, $otp['code'], (string) $request->session()->getId(), (int) $data['version']);
        }
        return $this->json([
            'ok' => true, 'request_id' => (int) $approval->id, 'version' => (int) $approval->version,
            'status' => $approval->status, 'server_time' => now()->toIso8601String(),
            'message' => $approval->auto_submitted_at ? 'سهمیه تأیید شد و سفارش به صف مدیر فروش رفت.'
                : 'درخواست سهمیه تأیید شد. فروشنده باید همان پیش‌فاکتور را ثبت نهایی کند.',
        ]);
    }

    public function reject(Request $request, string $uuid, SalesQuotaApprovalService $service): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1500'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $approval = $service->reject($request->user(), $uuid, $data['reason'], (int) $data['version']);
        return $this->json([
            'ok' => true, 'request_id' => (int) $approval->id, 'version' => (int) $approval->version,
            'status' => $approval->status, 'server_time' => now()->toIso8601String(),
            'message' => $approval->status === 'stale' ? 'اطلاعات پیش‌فاکتور تغییر کرده است؛ درخواست جدید لازم است.' : 'درخواست سهمیه رد شد.',
        ]);
    }

    public function retrySms(Request $request, string $uuid, int $outboxId, SalesQuotaAccess $access, SalesQuotaOutboxService $outbox): JsonResponse
    {
        abort_unless($access->canApprove($request->user()), 403);
        $approval = $access->assignedRequests($request->user())->where('uuid', $uuid)->firstOrFail();
        $outbox->retry($request->user(), $approval, $outboxId);
        return $this->json(['ok' => true, 'message' => 'پیامک برای تلاش مجدد در صف قرار گرفت.', 'server_time' => now()->toIso8601String()]);
    }

    private function statusMessage(string $status): string
    {
        return match ($status) {
            'pending' => 'درخواست شما در انتظار تصمیم مدیر فروش است.',
            'approved' => 'سهمیه تأیید شد. همین پیش‌فاکتور را ثبت نهایی کنید.',
            'rejected' => 'درخواست سهمیه رد شده است.',
            'expired' => 'مهلت درخواست یا مجوز پایان یافته است.',
            'cancelled' => 'درخواست سهمیه لغو شده است.',
            'stale' => 'درخواست قبلی در حال حاضر معتبر نیست. سهمیه را دوباره بررسی کنید تا در صورت نیاز برای همین پیش‌فاکتور درخواست تازه بفرستید.',
            'consumed' => 'مجوز هنگام ارسال رسمی پیش‌فاکتور مصرف شده است.',
            default => 'وضعیت درخواست سهمیه به‌روز شد.',
        };
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store');
    }
}
