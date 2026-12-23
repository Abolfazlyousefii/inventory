<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Support\IranLocations;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerApiController extends Controller
{
    public function search(Request $request)
    {
        $request->validate(['q' => 'nullable|string|max:255']);
        $q = trim((string)$request->query('q',''));
        if ($q === '') {
            return response()->json(['data' => ['customers' => []]]);
        }

        $terms = collect([
            $q,
            $this->normalizeDigits($q),
            $this->toPersianDigits($q),
            $this->toArabicDigits($q),
        ])->map(fn ($term) => trim((string) $term))
            ->filter()
            ->unique()
            ->values();
        $fullNameExpression = DB::connection()->getDriverName() === 'sqlite'
            ? "TRIM(COALESCE(first_name, '') || ' ' || COALESCE(last_name, ''))"
            : "TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')))";

        // Match both stored alphabets without rewriting customer names.
        $normalizedName = strtr($q, ['ي' => 'ی', 'ك' => 'ک']);
        $normalizedNameLike = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $normalizedName).'%';
        $nameExpressions = ['first_name', 'last_name', 'name', $fullNameExpression];

        $ownership = app(\App\Services\CustomerOwnership::class);
        $canSellAny = $ownership->canSellAny($request->user());
        $code = $this->normalizeDigits($q);
        $directId = preg_match('/^\d{1,12}$/D', $code) ? (int) $code : 0;
        $exact = preg_match('/^\d{1,12}$/D', $code)
            ? (Customer::where('crm_customer_id', $code)->first()
                ?? Customer::find((int) $code))
            : null;
        $items = Customer::query()
            ->with('assignment.seller:id,name,is_active,can_access_erp')
            ->with('phones:id,customer_id,phone,is_primary')
            ->withBalance()
            ->where(function($qq) use ($terms, $fullNameExpression, $normalizedNameLike, $nameExpressions, $exact, $directId){
                if ($exact) $qq->orWhere('customers.id', $exact->id);
                if ($directId) $qq->orWhere('customers.id', $directId);
                foreach ($terms as $term) {
                    $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%';
                    $compactLike = '%' . str_replace(['%', '_'], ['\%', '\_'], preg_replace('/[\s\-()]+/u', '', $term)) . '%';

                    $qq->orWhere('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhereRaw("{$fullNameExpression} LIKE ?", [$like])
                        ->orWhere('mobile', 'like', $like);

                    $qq->orWhereHas('phones', fn ($phoneQuery) => $phoneQuery->where('phone', 'like', $like));

                    if ($compactLike !== '%%') {
                        $qq->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(mobile, ''), ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?", [$compactLike])
                            ->orWhereHas('phones', fn ($phoneQuery) => $phoneQuery->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?", [$compactLike]));
                    }
                }
                foreach ($nameExpressions as $expression) {
                    $qq->orWhereRaw("REPLACE(REPLACE({$expression}, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$normalizedNameLike]);
                }
            })
            ->orderByRaw('CASE WHEN customers.id = ? THEN 0 ELSE 1 END', [$exact?->id ?? 0])
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(function ($c) use ($canSellAny, $request) {
                if (!$c->is_active || (!$canSellAny && $c->assignment?->seller_id !== $request->user()->id)) {
                    return [
                        'id' => $c->id, 'code' => $c->crm_customer_id ?: $c->id,
                        'name' => $c->display_name, 'mobile' => $c->mobile, 'is_active' => (bool) $c->is_active,
                        'owner_name' => $c->assignment?->seller?->name,
                        'requires_approval' => true,
                        'can_request' => (bool) ($c->is_active && $c->assignment?->seller?->is_active && $c->assignment?->seller?->can_access_erp),
                    ];
                }
                return [
                'id' => $c->id,
                'code' => $c->crm_customer_id ?: $c->id,
                'requires_approval' => false,
                'owner_name' => $c->assignment?->seller?->name,
                'name' => $c->display_name,
                'first_name' => $c->first_name,
                'last_name' => $c->last_name,
                'mobile' => $c->mobile,
                'phones' => $c->phones->map(fn ($phone) => [
                    'phone' => (string) $phone->phone,
                    'is_primary' => (bool) $phone->is_primary,
                ])->values()->all(),
                'address' => $c->address,
                'postal_code' => $c->postal_code,
                'extra_description' => $c->extra_description,
                'province_id' => (int)($c->province_id ?? 0),
                'city_id' => (int)($c->city_id ?? 0),
                'debt' => (int)$c->debt,
                'credit' => (int)$c->credit,
                'balance' => (int) $c->balance,
                'balance_status' => $c->balance_status,
                'balance_status_label' => $c->balance_status_label,
                'balance_amount' => (int) $c->balance_amount,
                'reservation_tier' => $c->reservation_tier,
                'reservation_tier_label' => $this->reservationTierLabel($c->reservation_tier),
                'reservation_duration_label' => $this->reservationDurationLabel($c->reservation_tier),
                ];
            })
            ->values();

        return response()->json(['data' => ['customers' => $items]])->header('Cache-Control', 'private, no-store');
    }

    private function normalizeDigits(string $value): string
    {
        return strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }

    private function toPersianDigits(string $value): string
    {
        return strtr($this->normalizeDigits($value), [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ]);
    }

    private function toArabicDigits(string $value): string
    {
        return strtr($this->normalizeDigits($value), [
            '0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤',
            '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩',
        ]);
    }


    private function reservationTierLabel(?string $tier): string
    {
        return match ($tier) {
            'vip' => 'VIP',
            'normal' => 'معمولی',
            'new_or_low_purchase' => 'جدید / کم‌خرید',
            default => 'معمولی پیش‌فرض',
        };
    }

    private function reservationDurationLabel(?string $tier): string
    {
        return match ($tier) {
            'vip' => 'رزرو بدون محدودیت زمانی',
            'new_or_low_purchase' => 'رزرو ۱ ساعته',
            default => 'رزرو ۳ ساعته',
        };
    }

    public function show(Customer $customer)
    {
        $scope = request()->validate(['sale_authorization_context' => 'nullable|uuid', 'draft_uuid' => 'nullable|string|max:100']);
        $order = !empty($scope['draft_uuid']) ? \App\Models\PreinvoiceOrder::where('uuid', $scope['draft_uuid'])->where('created_by', request()->user()->id)->first() : null;
        app(\App\Services\CustomerSaleAuthorization::class)->assertCanSell($customer, request()->user(), $scope['sale_authorization_context'] ?? null, $order, read: true);
        $customer->load('phones:id,customer_id,phone,is_primary');
        $customer->loadSum([
            'ledgers as debit_sum' => fn ($q) => $q->effectiveForBalance()->where('type', 'debit'),
        ], 'amount')->loadSum([
            'ledgers as credit_sum' => fn ($q) => $q->effectiveForBalance()->where('type', 'credit'),
        ], 'amount');

        return response()->json([
            'data' => [
                'customer' => [
                    'id' => $customer->id,
                    'owner_name' => $customer->assignment()->with('seller:id,name')->first()?->seller?->name,
                    'name' => $customer->display_name,
                    'first_name' => $customer->first_name,
                    'last_name' => $customer->last_name,
                    'mobile' => $customer->mobile,
                    'phones' => $customer->phones->map(fn ($phone) => [
                        'phone' => (string) $phone->phone,
                        'is_primary' => (bool) $phone->is_primary,
                    ])->values()->all(),
                    'address' => $customer->address,
                    'postal_code' => $customer->postal_code,
                    'extra_description' => $customer->extra_description,
                    'province_id' => (int)($customer->province_id ?? 0),
                    'city_id' => (int)($customer->city_id ?? 0),
                    'debt' => (int)$customer->debt,
                    'credit' => (int)$customer->credit,
                    'balance' => (int) $customer->balance,
                    'balance_status' => $customer->balance_status,
                    'balance_status_label' => $customer->balance_status_label,
                    'balance_amount' => (int) $customer->balance_amount,
                    'reservation_tier' => $customer->reservation_tier,
                    'reservation_tier_label' => $this->reservationTierLabel($customer->reservation_tier),
                    'reservation_duration_label' => $this->reservationDurationLabel($customer->reservation_tier),
                ]
            ]
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'customer_name' => ['nullable', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'mobile' => ['required', 'string', 'max:20'],
            'additional_phones' => ['nullable', 'array', 'max:9'],
            'additional_phones.*' => ['nullable', 'string', 'max:20'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'address' => ['nullable', 'string', 'max:2000'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'extra_description' => ['nullable', 'string', 'max:2000'],
            'province_id' => ['nullable', 'integer'],
            'city_id' => ['nullable', 'integer'],
        ]);

        $name = trim((string) ($data['customer_name'] ?? $data['first_name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['customer_name' => 'نام مشتری را وارد کنید.']);
        }

        $mobile = PhoneNormalizer::normalize((string) $data['mobile']);
        if ($mobile === '') {
            throw ValidationException::withMessages(['mobile' => 'شماره موبایل معتبر نیست.']);
        }

        $additionalPhones = collect($data['additional_phones'] ?? [])
            ->map(fn ($phone) => trim((string) $phone))
            ->filter()
            ->map(fn ($phone) => PhoneNormalizer::normalize($phone))
            ->values();

        if ($additionalPhones->contains('')) {
            throw ValidationException::withMessages(['additional_phones' => 'یکی از شماره‌های تماس معتبر نیست.']);
        }

        $phoneNumbers = collect([$mobile])->merge($additionalPhones)->values();
        if ($phoneNumbers->unique()->count() !== $phoneNumbers->count()) {
            throw ValidationException::withMessages(['additional_phones' => 'شماره اصلی و شماره‌های دیگر نباید تکراری باشند.']);
        }

        $normalizedExistingPhones = Customer::query()->get(['id', 'mobile'])->contains(
            fn (Customer $candidate) => in_array(PhoneNormalizer::normalize((string) $candidate->mobile), $phoneNumbers->all(), true)
        );
        $registeredAdditionalPhone = CustomerPhone::query()->whereIn('phone', $phoneNumbers)->exists();
        if ($normalizedExistingPhones || $registeredAdditionalPhone) {
            throw ValidationException::withMessages(['mobile' => 'یکی از شماره‌های تماس قبلاً برای مشتری دیگری ثبت شده است.']);
        }

        $provinceId = !empty($data['province_id']) ? (int) $data['province_id'] : null;
        $cityId = !empty($data['city_id']) ? (int) $data['city_id'] : null;

        if ($provinceId && !IranLocations::provinceExists($provinceId)) {
            throw ValidationException::withMessages(['province_id' => 'استان انتخاب‌شده معتبر نیست.']);
        }

        if (!IranLocations::cityBelongsToProvince($provinceId, $cityId)) {
            throw ValidationException::withMessages(['city_id' => 'شهر انتخاب‌شده با استان انتخاب‌شده همخوانی ندارد.']);
        }

        $city = collect(IranLocations::cities($provinceId))->firstWhere('id', $cityId);
        $customer = DB::transaction(function () use ($data, $name, $mobile, $phoneNumbers, $provinceId, $cityId, $city, $request) {
            $customer = Customer::create([
                'first_name' => $name,
                'last_name' => $data['last_name'] ?? null,
                'mobile' => $mobile,
                'company_name' => $data['company_name'] ?? null,
                'city' => $city['name'] ?? null,
                'notes' => $data['notes'] ?? null,
                'address' => $data['address'] ?? null,
                'postal_code' => $data['postal_code'] ?? null,
                'extra_description' => $data['extra_description'] ?? null,
                'province_id' => $provinceId,
                'city_id' => $cityId,
                'is_active' => true,
            ]);

            foreach ($phoneNumbers as $index => $phone) {
                $customer->phones()->create([
                    'phone' => $phone,
                    'is_primary' => $index === 0,
                ]);
            }

            app(\App\Services\CustomerOwnership::class)->assignNewCustomer($customer, $request->user());

            return $customer;
        });

        return response()->json([
            'data' => [
                'customer' => [
                    'id' => $customer->id,
                    'name' => $customer->display_name,
                    'first_name' => $customer->first_name,
                    'last_name' => $customer->last_name,
                    'mobile' => $customer->mobile,
                    'phones' => $customer->phones()->get(['phone', 'is_primary'])->map(fn ($phone) => [
                        'phone' => (string) $phone->phone,
                        'is_primary' => (bool) $phone->is_primary,
                    ])->values()->all(),
                    'address' => $customer->address,
                    'postal_code' => $customer->postal_code,
                    'extra_description' => $customer->extra_description,
                    'province_id' => (int) ($customer->province_id ?? 0),
                    'city_id' => (int) ($customer->city_id ?? 0),
                ],
            ],
        ], 201);
    }
}
