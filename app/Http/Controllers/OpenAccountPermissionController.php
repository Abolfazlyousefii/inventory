<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Support\DiamondCustomers;
use App\Support\OpenAccountAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class OpenAccountPermissionController extends Controller
{
    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $actor = $request->user();
        abort_unless(OpenAccountAccess::canManage($actor), 403);
        abort_if(DiamondCustomers::ready(), 403, 'عضویت مشتری را از بخش مشتریان دایموند در پیکربندی تغییر دهید.');
        $data = $request->validate([
            'allowed' => ['required', 'boolean'],
            'version' => ['required', 'integer', 'min:0'],
        ], [
            'allowed.*' => 'وضعیت مجوز فروش حساب‌باز معتبر نیست.',
            'version.*' => 'صفحه را به‌روز کنید و دوباره وضعیت مجوز را بررسی کنید.',
        ]);

        $allowed = (bool) $data['allowed'];
        OpenAccountAccess::setAllowed($customer, $actor, $allowed, (int) $data['version']);

        $statement = ['customer' => $customer] + $request->only(['from', 'to', 'page']);

        return redirect()->route('account-statements.show', $statement)->with('success', $allowed
            ? 'مجوز فروش حساب‌باز برای این مشتری فعال شد.'
            : 'مجوز فروش حساب‌باز این مشتری لغو شد.');
    }
}
