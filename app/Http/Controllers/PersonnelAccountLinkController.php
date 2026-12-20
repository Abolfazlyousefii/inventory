<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\PersonnelAccountLink;
use App\Models\User;
use App\Support\AccountStatementAccess;
use App\Support\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PersonnelAccountLinkController extends Controller
{
    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor && AccountStatementAccess::canManagePersonnelLinks($actor), 403);
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'link_confirmed' => ['required', 'in:1'],
        ], [
            'user_id.required' => 'یک نفر را از فهرست پرسنل انتخاب کنید.',
            'link_confirmed.*' => 'تطابق پرسنل انتخاب‌شده با صاحب حساب را تأیید کنید.',
        ]);

        DB::transaction(function () use ($customer, $actor, $data) {
            $employee = User::activeErpUsers()->where('show_in_organization_chart', true)
                ->whereKey($data['user_id'])->lockForUpdate()->first();
            if (! $employee) {
                throw ValidationException::withMessages(['user_id' => 'عضو فعال چارت سازمانی را انتخاب کنید.']);
            }
            $account = $this->lockActiveCustomer($customer);
            $existing = PersonnelAccountLink::where('customer_id', $account->id)
                ->orWhere('user_id', $employee->id)->lockForUpdate()->first();
            if ($existing) {
                throw ValidationException::withMessages(['user_id' => 'این حساب یا این عضو پرسنل قبلاً متصل شده است. ابتدا اتصال قبلی را بررسی کنید.']);
            }

            try {
                $link = PersonnelAccountLink::create([
                    'user_id' => $employee->id, 'customer_id' => $account->id, 'linked_by' => $actor->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['user_id' => 'اتصال هم‌زمان ثبت شد. صفحه را تازه کنید و اتصال را بررسی کنید.']);
            }
            ActivityLogger::logForActor($actor->id, 'personnel_account_link_created', $account,
                'اتصال پرسنل به حساب برای ثبت مساعده ایجاد شد.', [
                    'link_id' => $link->id, 'user_id' => $employee->id, 'customer_id' => $account->id,
                ]);
        }, 3);

        return redirect()->route('account-statements.show', $customer)
            ->with('success', 'اتصال پرسنل ثبت شد. اسناد قبلی تغییری نکردند.');
    }

    public function destroy(Request $request, Customer $customer): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor && AccountStatementAccess::canManagePersonnelLinks($actor), 403);
        $data = $request->validate([
            'link_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ], [
            'reason.required' => 'دلیل قطع اتصال را بنویسید.',
            'reason.min' => 'دلیل قطع اتصال باید حداقل ۳ حرف باشد.',
            'reason.max' => 'دلیل قطع اتصال باید حداکثر ۱۰۰۰ حرف باشد.',
        ]);

        DB::transaction(function () use ($customer, $actor, $data) {
            $account = Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $link = PersonnelAccountLink::where('customer_id', $account->id)
                ->whereKey($data['link_id'])->lockForUpdate()->first();
            if (! $link) {
                throw ValidationException::withMessages(['link_id' => 'اتصال این حساب تغییر کرده است. صفحه را تازه کنید.']);
            }
            ActivityLogger::logForActor($actor->id, 'personnel_account_link_removed', $account,
                'اتصال پرسنل به حساب قطع شد. اسناد قبلی محفوظ است.', [
                    'link_id' => $link->id, 'user_id' => $link->user_id, 'customer_id' => $account->id,
                    'linked_by' => $link->linked_by, 'reason' => trim($data['reason']),
                ]);
            $link->delete();
        }, 3);

        return redirect()->route('account-statements.show', $customer)
            ->with('success', 'اتصال پرسنل قطع شد. اسناد قبلی تغییری نکردند.');
    }

    private function lockActiveCustomer(Customer $customer): Customer
    {
        $account = Customer::active()->whereKey($customer->id)->lockForUpdate()->first();
        if (! $account) {
            throw ValidationException::withMessages(['customer_id' => 'اتصال پرسنل فقط برای حساب فعال امکان‌پذیر است.']);
        }

        return $account;
    }
}
