<?php

namespace App\Http\Controllers;

use App\Services\CallReferrals;
use Illuminate\Http\Request;

final class CallReferralController extends Controller
{
    public function __construct(private readonly CallReferrals $referrals) {}

    private function json(array $data)
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        abort_unless($this->referrals->canCreate($request->user()), 403);
        $data = $request->validate([
            'request_key' => 'required|uuid', 'name' => 'required|string|max:150',
            'phone' => ['required', 'string', 'max:32', 'regex:/^[+0-9۰-۹٠-٩ ()-]+$/u'],
            'note' => 'required|string|max:2000',
        ]);

        return $this->json(['ok' => true, 'id' => $this->referrals->standalone($request->user(), $data)]);
    }

    public function sent(Request $request)
    {
        $request->validate(['page' => 'nullable|integer|between:1,1000000']);

        return $this->json($this->referrals->sent($request->user(), $request->integer('page', 1)));
    }

    public function mine(Request $request)
    {
        $request->validate(['closed' => 'nullable|boolean', 'upcoming' => 'nullable|boolean', 'page' => 'nullable|integer|between:1,1000000']);

        return $this->json($this->referrals->myTasks($request->user(), $request->boolean('closed'), $request->integer('page', 1), $request->boolean('upcoming')));
    }

    public function assign(Request $request, int $referral)
    {
        abort_unless($this->referrals->canManage($request->user()), 403);
        $data = $request->validate(['seller_id' => 'required|integer|min:1', 'due_date' => 'required|string|max:10']);
        $this->referrals->assign($request->user(), $referral, (int) $data['seller_id'], $data['due_date']);
        $message = 'فرصت فروش به کارهای فروشنده اضافه شد.';

        return $request->expectsJson() ? $this->json(['ok' => true, 'message' => $message]) : back()->with('success', $message);
    }

    public function close(Request $request, int $referral)
    {
        abort_unless($this->referrals->canManage($request->user()), 403);
        $data = $request->validate(['result' => 'required|string|max:1500']);
        $this->referrals->closeLead($request->user(), $referral, $data['result']);
        $message = 'فرصت فروش با ثبت دلیل بسته شد.';

        return $request->expectsJson() ? $this->json(['ok' => true, 'message' => $message]) : back()->with('success', $message);
    }

    public function reschedule(Request $request, int $referral)
    {
        $data = $request->validate([
            'result' => 'required|string|max:1500', 'due_date' => 'required|string|max:10',
            'history_count' => 'sometimes|integer|min:0',
        ]);
        $this->referrals->reschedule($request->user(), $referral, $data['due_date'], $data['result'], $request->integer('history_count'));

        return $this->json(['ok' => true, 'message' => 'یادداشت و تاریخ پیگیری بعدی ثبت شد.']);
    }

    public function finish(Request $request, int $referral)
    {
        $data = $request->validate(['result' => 'required|string|max:1500']);
        $this->referrals->finish($request->user(), $referral, $data['result']);

        return $this->json(['ok' => true, 'message' => 'نتیجهٔ پیگیری ثبت شد.']);
    }
}
