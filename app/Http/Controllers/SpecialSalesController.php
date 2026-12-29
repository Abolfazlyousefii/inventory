<?php

namespace App\Http\Controllers;

use App\Models\WarehouseSalesLimitRule;
use App\Services\{SalesQuotaAccess, SalesQuotaApprovalService, SalesQuotaDocument};
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class SpecialSalesController extends Controller
{
    public function index(Request $request, SalesQuotaAccess $access, SalesQuotaApprovalService $service)
    {
        $user = $request->user();
        $executive = $access->isExecutive($user);
        abort_unless($executive || $access->canApprove($user), 403);
        $data = $request->validate([
            'request' => 'nullable|uuid', 'q' => 'nullable|string|max:80', 'history' => 'sometimes|boolean',
        ]);
        $history = $request->boolean('history');
        $search = trim($data['q'] ?? '');
        $rows = $service->inbox($user, [
            'status'=>$history ? 'all' : 'pending', 'q'=>$search,
            'seller_id'=>null, 'from'=>null, 'to'=>null,
        ]);
        $selected = null;
        $canAct = $otpReady = $proposal = false;
        $items = collect();
        if (isset($data['request'])) {
            $scope = $executive ? $access->reviewQueue($user) : $access->assignedRequests($user);
            $selected = $scope->with(['customer','seller','requester','approver','order'])
                ->where('uuid', $data['request'])->firstOrFail();
            $selected->display_status = $service->displayStatus($selected);
            $items = collect($selected->items_snapshot);
            $proposal = SalesQuotaDocument::proposal($selected) !== null;
            if ($selected->display_status === 'pending' && $access->canAct($user, $selected)) {
                $rule = WarehouseSalesLimitRule::find($selected->rule_id, ['id','version','settings','enabled_at','archived_at']);
                if ($selected->order && $rule) {
                    try {
                        $live = $service->assessmentForApproval($selected, $selected->order, $rule, false);
                        $items = collect($live['results']);
                        $canAct = true;
                        $otpReady = $service->hasUsableChallenge($selected, $user, $request->session()->getId());
                    } catch (ValidationException) {
                        $selected->display_status = 'stale';
                    }
                }
            }
        }
        return response()->view('commercial.special-sales', compact('rows', 'history', 'search', 'executive',
            'selected', 'canAct', 'items', 'otpReady', 'proposal'))->header('Cache-Control', 'private, no-store');
    }

    public function decide(Request $request, string $uuid, SalesQuotaAccess $access, SalesQuotaApprovalService $service)
    {
        $user = $request->user();
        abort_unless($access->isExecutive($user) || $access->canApprove($user), 403);
        $secret = $request->input('code');
        $request->request->remove('code');
        $data = $request->validate([
            'action' => 'required|in:forward,reject,otp,approve',
            'version' => 'required|integer|min:1', 'reason' => 'nullable|string|max:1500',
        ]);
        $version = (int) $data['version'];
        $reason = trim($data['reason'] ?? '');
        $session = $request->session()->getId();
        $route = 'commercial.special-sales.index';
        switch ($data['action']) {
            case 'forward':
                $result = $service->forward($user, $uuid, $version, $reason);
                $message = 'درخواست برای مهندس دست‌آموز ارسال شد.';
                break;
            case 'reject':
                $result = $service->reject($user, $uuid, $reason, $version);
                $message = 'درخواست رد شد و دلیل آن برای فروشنده ثبت شد.';
                break;
            case 'otp':
                $service->sendOtp($user, $uuid, $session, $version);
                return redirect()->route($route, ['request'=>$uuid])->with('quota_notice', 'کد تأیید به شمارهٔ ثبت‌شدهٔ شما ارسال شد.');
            case 'approve':
                $code = is_string($secret) ? PhoneNormalizer::normalizeDigits(trim($secret)) : '';
                if (!preg_match('/^[0-9]{6}$/D', $code)) {
                    throw ValidationException::withMessages(['otp'=>'کد شش‌رقمی پیامک را وارد کنید.']);
                }
                $result = $service->approve($user, $uuid, $code, $session, $version);
                $message = $result->auto_submitted_at ? 'سهمیه تأیید و پیش‌فاکتور به صف مدیر فروش ارسال شد.'
                    : 'سهمیه تأیید شد. فروشنده باید همین پیش‌فاکتور را ثبت نهایی کند.';
                break;
        }
        return redirect()->route($route)->with('quota_notice', $result->status === 'stale'
            ? 'سفارش تغییر کرده و درخواست نیاز به بررسی دوباره دارد.' : $message);
    }
}
