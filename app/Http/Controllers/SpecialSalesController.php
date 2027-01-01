<?php

namespace App\Http\Controllers;

use App\Services\{SalesQuotaAccess, SalesQuotaApprovalService};
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Validation\ValidationException;

final class SpecialSalesController extends Controller
{
    private const INDEX = 'commercial.special-sales.index';

    public function index(Request $request, SalesQuotaAccess $access, SalesQuotaApprovalService $service)
    {
        $user = $request->user();
        $executive = $access->isExecutive($user);
        abort_unless($executive || $access->canApprove($user), 403);
        $data = $request->validate([
            'request' => 'nullable|uuid', 'q' => 'nullable|string|max:80', 'history' => 'sometimes|boolean',
            'page' => 'sometimes|integer|min:1',
        ]);
        $history = $request->boolean('history');
        $search = trim($data['q'] ?? '');
        $rows = $service->inbox($user, [
            'status' => $history ? 'history' : 'pending', 'q' => $search,
            'seller_id' => null, 'from' => null, 'to' => null,
        ]);

        // A notification may point outside the current page or to an already closed request.
        $selected = $rows->getCollection()->first();
        if (isset($data['request'])) {
            $selected = $rows->getCollection()->firstWhere('uuid', $data['request']);
            if (!$selected) {
                $scope = $executive ? $access->reviewQueue($user) : $access->assignedRequests($user);
                $selected = $scope->where('uuid', $data['request'])->firstOrFail();
            }
        } elseif ($rows->currentPage() > $rows->lastPage()) {
            return redirect()->route(self::INDEX, ['page' => $rows->lastPage()] + $request->only('q', 'history'));
        }

        $canAct = $emergencyApproval = false;
        $exceptions = collect();
        if ($selected) {
            $selected->loadMissing([
                'customer', 'seller:id,name', 'requester:id,name', 'forwardedBy:id,name', 'decidedBy:id,name', 'order:id,uuid,customer_id,total_price',
            ]);
            $assessment = null;
            $selected->display_status = $service->displayStatus($selected, $assessment);
            $pending = $selected->display_status === 'pending';
            $items = $pending && $assessment ? $assessment['results'] : $selected->items_snapshot;
            $exceptions = collect($items)->whereIn('result', ['approval_required', 'absolute_limit']);
            if ($pending && $assessment && $exceptions->isNotEmpty()) {
                $emergencyApproval = $access->canApproveEmergency($user, $selected);
                $canAct = $emergencyApproval || $access->canAct($user, $selected);
            }
        }

        return response()->view('commercial.special-sales', compact('rows', 'history', 'search', 'executive',
            'selected', 'canAct', 'exceptions', 'emergencyApproval'))->header('Cache-Control', 'private, no-store');
    }

    public function decide(Request $request, string $uuid, SalesQuotaAccess $access, SalesQuotaApprovalService $service)
    {
        $user = $request->user();
        abort_unless($access->isExecutive($user) || $access->canApprove($user), 403);
        abort_if($request->has('code'), 422);
        $params = $request->only('q', 'history', 'page');
        try {
            $data = $request->validate([
                'action' => 'required|in:forward,reject,system_approve,emergency_approve',
                'version' => 'required|integer|min:1', 'reason' => 'nullable|string|max:1500',
            ]);
            $version = (int) $data['version'];
            $reason = trim($data['reason'] ?? '');
            $result = match ($data['action']) {
                'forward' => $service->forward($user, $uuid, $version, $reason),
                'reject' => $service->reject($user, $uuid, $reason, $version),
                'emergency_approve' => $service->approveEmergency($user, $uuid, $version, $reason),
                'system_approve' => $service->approveSystem($user, $uuid, $version),
            };
        } catch (ValidationException $error) {
            // When the first row was selected automatically, another request may now be first.
            throw $error->redirectTo(route(self::INDEX, ['request' => $uuid] + $params));
        } catch (HttpExceptionInterface|ModelNotFoundException $error) {
            // A colleague may just have decided or forwarded this row. Only refresh a
            // previously visible request, never reveal whether an unrelated UUID exists.
            if ($request->expectsJson() || ($error instanceof HttpExceptionInterface && $error->getStatusCode() !== 409)) {
                throw $error;
            }
            $scope = $access->isExecutive($user) ? $access->reviewQueue($user) : $access->assignedRequests($user);
            $current = $scope->where('uuid', $uuid)->first(['version', 'status', 'expires_at']);
            if (!$current || ($current->version === $version && $current->status === 'pending' && $current->expires_at?->isFuture())) {
                throw $error;
            }
            return redirect()->route(self::INDEX, ['request' => $uuid] + $params)
                ->with('quota_conflict', 'وضعیت درخواست تغییر کرده است. تصمیم شما ثبت نشد. وضعیت تازه را بررسی کنید.');
        }

        $stale = 'سفارش تغییر کرده و درخواست نیاز به بررسی دوباره دارد.';
        $message = match ($data['action']) {
            'forward' => 'درخواست برای بررسی نهایی به مدیر داخلی ارجاع شد.',
            'reject' => 'درخواست رد شد و دلیل آن برای فروشنده ثبت شد.',
            default => $result->auto_submitted_at
                ? 'سهمیه تأیید شد و پیش‌فاکتور به صف تعیین شرایط فروش رفت.'
                : 'سهمیه تأیید شد. فروشنده باید همین پیش‌فاکتور را ثبت نهایی کند.',
        };
        if ($data['action'] === 'forward' && $request->expectsJson()) {
            $forwarded = $result->status === 'pending' && $result->executive_id && $result->forwarded_at;
            return response()->json([
                'ok' => $forwarded, 'uuid' => $result->uuid, 'version' => $result->version,
                'status' => $result->status, 'stage' => $forwarded ? 'executive' : null,
                'message' => $forwarded ? $message : $stale,
            ], $forwarded ? 200 : 409)->header('Cache-Control', 'private, no-store');
        }
        $redirect = redirect()->route(self::INDEX, $params);
        return $result->status === 'stale'
            ? $redirect->with('quota_conflict', $stale)
            : $redirect->with('quota_notice', $message);
    }
}
