<?php

namespace App\Http\Controllers;

use App\Models\SellerBusinessCard;
use App\Models\SellerBusinessCardLead;
use App\Models\User;
use App\Services\Personnel\PersonnelDates;
use App\Services\SellerCardCustomerRegistration;
use App\Support\PageAccessCatalog;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SellerBusinessCardController extends Controller
{
    public function show(Request $request)
    {
        $seller = $this->seller($request);
        $card = $seller->sellerBusinessCard()->first();
        $accountPhone = SellerBusinessCard::accountPhone($seller);
        $publishedPhone = $card?->publishedPhone($seller);
        $profilePhoto = $seller->messengerProfile()->first();
        $publicUrl = $card?->is_published
            ? route('seller-card.public.show', ['card' => $card->public_key])
            : null;

        return response()->view('seller-card.show', compact('seller', 'accountPhone', 'publishedPhone', 'profilePhoto', 'publicUrl'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request)
    {
        $seller = $this->seller($request);
        $data = $request->validate(['is_published' => ['required', 'boolean']]);

        $card = $seller->sellerBusinessCard()->firstOrCreate([], ['public_key' => (string) Str::uuid()]);
        $card->update([
            'work_phone' => $request->boolean('is_published') ? SellerBusinessCard::accountPhone($seller) : null,
            'is_published' => $data['is_published'],
        ]);

        return redirect()->route('seller-card.show')->with('success', $card->is_published
            ? 'کارت ویزیت عمومی فعال است و می‌توانی لینک یا QR را به اشتراک بگذاری.'
            : 'کارت ویزیت عمومی غیرفعال شد.');
    }

    public function inbox(Request $request)
    {
        $seller = $this->seller($request);
        $card = $seller->sellerBusinessCard()->first();
        $canRegisterPerson = PageAccessCatalog::userCanRoute($seller, 'persons.store');
        $statuses = SellerBusinessCardLead::STATUSES;
        $filter = $request->query('status');
        $filter = is_string($filter) && isset($statuses[$filter]) ? $filter : null;
        $search = $request->query('q');
        $search = is_string($search) ? Str::substr(trim($search), 0, 70) : '';
        $counts = $card?->leads()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all() ?? [];
        $leads = $card?->leads()
            ->when($filter, fn ($query) => $query->where('status', $filter))
            ->when($search !== '', function ($query) use ($search) {
                $mobile = PhoneNormalizer::normalize($search);
                $query->where(function ($query) use ($search, $mobile) {
                    $query->where('name', 'like', '%'.$search.'%')->orWhere('shop', 'like', '%'.$search.'%');
                    if ($mobile !== '') {
                        $query->orWhere('mobile', 'like', '%'.$mobile.'%');
                    }
                });
            })
            ->latest()->orderByDesc('id')->paginate(15)->withQueryString();

        return response()->view('seller-card.inbox', compact('leads', 'counts', 'statuses', 'filter', 'search', 'canRegisterPerson'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function followup(Request $request, int $lead)
    {
        $lead = $this->ownedLead($request, $lead);
        $canRegisterPerson = PageAccessCatalog::userCanRoute($request->user(), 'persons.store');

        return response()->view('seller-card.followup', compact('lead', 'canRegisterPerson'))->header('Cache-Control', 'private, no-store');
    }

    public function registerPerson(Request $request, int $lead, SellerCardCustomerRegistration $registration)
    {
        $seller = $this->seller($request);
        abort_unless(PageAccessCatalog::userCanRoute($seller, 'persons.store'), 403);
        $lead = $this->ownedLead($request, $lead);
        $registration->register($lead, $seller);

        return redirect()->route('seller-card.inbox')->with('success', 'درخواست به پرونده مشتری در بخش اشخاص متصل شد.');
    }

    public function updateFollowup(Request $request, int $lead)
    {
        $lead = $this->ownedLead($request, $lead);
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(SellerBusinessCardLead::STATUSES))],
            'note' => ['nullable', 'string', 'max:350'],
            'due_date' => ['nullable', 'required_with:due_time', 'string', 'max:10'],
            'due_time' => ['nullable', 'required_with:due_date', 'date_format:H:i'],
            'version' => ['required', 'integer', 'min:1'],
        ], [
            'due_date.required_with' => 'تاریخ پیگیری را وارد کنید.',
            'due_time.required_with' => 'ساعت پیگیری را وارد کنید.',
        ]);

        $dueAt = ! empty($data['due_date'])
            ? PersonnelDates::parse($data['due_date'], 'due_date')->setTimeFromTimeString($data['due_time'])
            : null;

        $updated = SellerBusinessCardLead::whereKey($lead->id)->where('version', $data['version'])->update([
            'status' => $data['status'],
            'note' => $data['note'] ?? null,
            'due_at' => $dueAt,
            'version' => (int) $data['version'] + 1,
        ]);

        if ($updated === 0) {
            return redirect()->route('seller-card.followup', $lead)
                ->with('error', 'این درخواست قبلاً به‌روز شده است. آخرین پیگیری را بررسی کن و دوباره ذخیره کن.');
        }

        return redirect()->route('seller-card.inbox')->with('success', 'پیگیری ذخیره شد.');
    }

    private function seller(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->canUseSellerBusinessCard(), 403);

        return $user;
    }

    private function ownedLead(Request $request, int $lead): SellerBusinessCardLead
    {
        $card = $this->seller($request)->sellerBusinessCard()->firstOrFail();

        return $card->leads()->findOrFail($lead);
    }
}
