<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\IranLocations;
use App\Support\PersonStatusAccess;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\PersonDirectoryService;

class PersonController extends Controller
{
    public function index(Request $request, PersonDirectoryService $directory)
    {
        $role = in_array($request->query('role'), ['customer', 'supplier', 'both'], true)
            ? (string) $request->query('role')
            : '';
        $status = in_array($request->query('status'), ['active', 'inactive'], true)
            ? (string) $request->query('status')
            : '';
        $sellerId = (string) $request->query('seller_id', '');
        if ($sellerId !== 'unassigned' && ($sellerId === '' || ! ctype_digit($sellerId))) {
            $sellerId = '';
        }
        $balanceStatus = in_array($request->query('balance_status'), ['debt', 'credit', 'settled'], true)
            ? (string) $request->query('balance_status')
            : '';
        // Only the pre-invoice shortcut opens a customer-only registration form.
        // The person directory always uses its single role-selecting modal.
        $createType = $request->query('source') === 'preinvoice'
            && $request->query('create') === 'customer'
                ? 'customer'
                : '';
        $sort = in_array($request->query('sort'), ['updated', 'created', 'oldest', 'name'], true)
            ? (string) $request->query('sort')
            : 'updated';
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'role' => $role,
            'status' => $status,
            'seller_id' => $sellerId,
            'balance_status' => $balanceStatus,
            'sort' => $sort,
        ];

        $people = $directory->paginate($filters);

        $canManageCustomerStatus = PersonStatusAccess::allows($request->user());

        if ($request->boolean('fragment') || $request->expectsJson()) {
            return response()->json([
                'html' => view('persons.partials.rows', compact('people', 'canManageCustomerStatus'))->render(),
                'next_url' => $people->nextPageUrl(),
                'count' => $people->count(),
            ])->header('Cache-Control', 'private, no-store');
        }

        $sellers = User::query()
            ->where('is_active', true)
            ->whereIn('id', DB::table('customer_assignments')->select('seller_id')->distinct())
            ->orderBy('name')
            ->get(['id', 'name']);

        $stats = [
            'customers' => Customer::query()->count(),
            'active_customers' => Customer::query()->where('is_active', true)->count(),
            'inactive_customers' => Customer::query()->where('is_active', false)->count(),
            'suppliers' => Supplier::query()
                ->where(fn ($query) => $query->whereNull('is_inventory_adjustment_source')->orWhere('is_inventory_adjustment_source', false))
                ->count(),
        ];

        return view('persons.index', [
            'people' => $people,
            'q' => $filters['q'],
            'role' => $role,
            'status' => $status,
            'sellerId' => $sellerId,
            'balanceStatus' => $balanceStatus,
            'createType' => $createType,
            'sort' => $sort,
            'sellers' => $sellers,
            'stats' => $stats,
            'canManageCustomerStatus' => $canManageCustomerStatus,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'mobile' => ['required', 'string', 'max:20'],
            'additional_phones' => ['nullable', 'array', 'max:9'],
            'additional_phones.*' => ['nullable', 'string', 'max:20'],
            'types' => ['required', 'array', 'min:1'],
            'types.*' => ['required', Rule::in(['customer', 'supplier'])],
            'address' => ['nullable', 'string', 'max:1000'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:2000'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'customer_city' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'reservation_tier' => ['nullable', Rule::in(['vip', 'normal', 'new_or_low_purchase'])],
            'province_id' => ['nullable', 'integer'],
            'city_id' => ['nullable', 'integer'],
        ]);

        $data['mobile'] = PhoneNormalizer::normalize((string) $data['mobile']);
        if ($data['mobile'] === '') {
            throw ValidationException::withMessages(['mobile' => 'شماره تماس معتبر نیست.']);
        }

        $rawAdditionalPhones = collect($data['additional_phones'] ?? [])
            ->map(fn ($phone) => trim((string) $phone))
            ->filter()
            ->values();
        $additionalPhones = $rawAdditionalPhones
            ->map(fn ($phone) => PhoneNormalizer::normalize($phone))
            ->values();

        if ($additionalPhones->contains('')) {
            throw ValidationException::withMessages(['additional_phones' => 'یکی از شماره‌های تماس معتبر نیست.']);
        }

        $customerPhoneNumbers = collect([$data['mobile']])->merge($additionalPhones)->values();
        if ($customerPhoneNumbers->unique()->count() !== $customerPhoneNumbers->count()) {
            throw ValidationException::withMessages(['additional_phones' => 'شماره اصلی و شماره‌های دیگر نباید تکراری باشند.']);
        }
        $data['customer_phone_numbers'] = $customerPhoneNumbers->all();

        $types = collect($data['types'])->unique()->values();
        $provinceId = !empty($data['province_id']) ? (int) $data['province_id'] : null;
        $cityId = !empty($data['city_id']) ? (int) $data['city_id'] : null;
        $customerCity = $this->resolveCustomerCityName($provinceId, $cityId, $data['customer_city'] ?? null);

        if ($provinceId && !IranLocations::provinceExists($provinceId)) {
            throw ValidationException::withMessages(['province_id' => 'استان انتخاب‌شده معتبر نیست.']);
        }

        if (!IranLocations::cityBelongsToProvince($provinceId, $cityId)) {
            throw ValidationException::withMessages(['city_id' => 'شهر انتخاب‌شده با استان انتخاب‌شده همخوانی ندارد.']);
        }

        if ($types->contains('customer')) {
            $duplicateCustomer = Customer::query()->get(['id', 'mobile'])->contains(
                fn (Customer $candidate): bool => in_array(PhoneNormalizer::normalize((string) $candidate->mobile), $data['customer_phone_numbers'], true)
            );
            $duplicateCustomerPhone = CustomerPhone::query()
                ->whereIn('phone', $data['customer_phone_numbers'])
                ->exists();
            if ($duplicateCustomer || $duplicateCustomerPhone) {
                return back()
                    ->withErrors(['mobile' => 'شماره تماس برای یک مشتری دیگر ثبت شده است.'])
                    ->withInput();
            }
        }

        if ($types->contains('supplier') && Supplier::query()->get(['id', 'phone'])->contains(
            fn (Supplier $candidate): bool => PhoneNormalizer::normalize((string) $candidate->phone) === $data['mobile']
        )) {
            return back()->withErrors(['mobile' => 'این شماره تماس قبلاً برای تأمین‌کننده دیگری ثبت شده است.'])->withInput();
        }

        $actor = $request->user();
        DB::transaction(function () use ($data, $types, $provinceId, $cityId, $customerCity, $actor) {
            if ($types->contains('customer')) {
                $customer = Customer::create([
                    'first_name' => $data['name'],
                    'last_name' => null,
                    'mobile' => $data['mobile'],
                    'company_name' => $data['company_name'] ?? null,
                    'city' => $customerCity,
                    'notes' => $data['notes'] ?? null,
                    'reservation_tier' => $data['reservation_tier'] ?? null,
                    'address' => $data['address'] ?? null,
                    'postal_code' => $data['postal_code'] ?? null,
                    'extra_description' => $data['description'] ?? null,
                    'province_id' => $provinceId,
                    'city_id' => $cityId,
                    'is_active' => true,
                ]);
                $this->syncCustomerPhones($customer, $data['customer_phone_numbers']);
                app(\App\Services\CustomerOwnership::class)->assignNewCustomerToCreator($customer, $actor);
            }

            if ($types->contains('supplier')) {
                $province = IranLocations::province($provinceId);
                $city = collect(IranLocations::cities($provinceId))->firstWhere('id', $cityId);

                Supplier::create([
                    'name' => $data['name'],
                    'phone' => $data['mobile'],
                    'province' => $province['name'] ?? null,
                    'city' => $city['name'] ?? null,
                    'address' => $data['address'] ?? null,
                    'postal_code' => $data['postal_code'] ?? null,
                    'additional_notes' => $data['description'] ?? null,
                ]);
            }
        });

        return redirect()->route('persons.index')->with('success', '✅ شخص جدید با موفقیت ثبت شد.');
    }

    public function update(Request $request, string $personKey)
    {
        [$customer, $supplier] = $this->findPersonByKey($personKey);
        abort_if(! $customer && ! $supplier, 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'mobile' => ['required', 'string', 'max:20'],
            'additional_phones' => ['nullable', 'array', 'max:9'],
            'additional_phones.*' => ['nullable', 'string', 'max:20'],
            'types' => ['required', 'array', 'min:1'],
            'types.*' => ['required', Rule::in(['customer', 'supplier'])],
            'address' => ['nullable', 'string', 'max:1000'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:2000'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'customer_city' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'reservation_tier' => ['nullable', Rule::in(['vip', 'normal', 'new_or_low_purchase'])],
            'province_id' => ['nullable', 'integer'],
            'city_id' => ['nullable', 'integer'],
        ]);

        $data['mobile'] = PhoneNormalizer::normalize((string) $data['mobile']);
        if ($data['mobile'] === '') {
            throw ValidationException::withMessages(['mobile' => 'شماره تماس معتبر نیست.']);
        }

        $rawAdditionalPhones = collect($data['additional_phones'] ?? [])
            ->map(fn ($phone) => trim((string) $phone))
            ->filter()
            ->values();
        $additionalPhones = $rawAdditionalPhones
            ->map(fn ($phone) => PhoneNormalizer::normalize($phone))
            ->values();

        if ($additionalPhones->contains('')) {
            throw ValidationException::withMessages(['additional_phones' => 'یکی از شماره‌های تماس معتبر نیست.']);
        }

        $customerPhoneNumbers = collect([$data['mobile']])->merge($additionalPhones)->values();
        if ($customerPhoneNumbers->unique()->count() !== $customerPhoneNumbers->count()) {
            throw ValidationException::withMessages(['additional_phones' => 'شماره اصلی و شماره‌های دیگر نباید تکراری باشند.']);
        }
        $data['customer_phone_numbers'] = $customerPhoneNumbers->all();

        $types = collect($data['types'])->unique()->values();
        $provinceId = !empty($data['province_id']) ? (int) $data['province_id'] : null;
        $cityId = !empty($data['city_id']) ? (int) $data['city_id'] : null;
        $customerCityFallback = array_key_exists('customer_city', $data) ? $data['customer_city'] : $customer?->city;
        $customerCity = $this->resolveCustomerCityName($provinceId, $cityId, $customerCityFallback);

        if ($provinceId && !IranLocations::provinceExists($provinceId)) {
            throw ValidationException::withMessages(['province_id' => 'استان انتخاب‌شده معتبر نیست.']);
        }

        if (!IranLocations::cityBelongsToProvince($provinceId, $cityId)) {
            throw ValidationException::withMessages(['city_id' => 'شهر انتخاب‌شده با استان انتخاب‌شده همخوانی ندارد.']);
        }

        $duplicateCustomer = Customer::query()->get(['id', 'mobile'])->contains(
            fn (Customer $candidate): bool => (int) $candidate->id !== (int) ($customer?->id ?? 0)
                && in_array(PhoneNormalizer::normalize((string) $candidate->mobile), $data['customer_phone_numbers'], true)
        );

        $duplicateCustomerPhone = CustomerPhone::query()
            ->whereIn('phone', $data['customer_phone_numbers'])
            ->when($customer, fn ($query) => $query->where('customer_id', '<>', $customer->id))
            ->exists();

        if ($types->contains('customer') && ($duplicateCustomer || $duplicateCustomerPhone)) {
            return back()
                ->withErrors(['mobile' => 'شماره تماس برای یک مشتری دیگر ثبت شده است.'])
                ->withInput();
        }

        $duplicateSupplier = Supplier::query()->get(['id', 'phone'])->contains(
            fn (Supplier $candidate): bool => (int) $candidate->id !== (int) ($supplier?->id ?? 0)
                && PhoneNormalizer::normalize((string) $candidate->phone) === $data['mobile']
        );

        if ($types->contains('supplier') && $duplicateSupplier) {
            return back()->withErrors(['mobile' => 'این شماره تماس قبلاً برای تأمین‌کننده دیگری ثبت شده است.'])->withInput();
        }

        $actor = $request->user();
        DB::transaction(function () use ($customer, $supplier, $data, $types, $provinceId, $cityId, $customerCity, $actor) {
            $province = IranLocations::province($provinceId);
            $city = collect(IranLocations::cities($provinceId))->firstWhere('id', $cityId);

            if ($types->contains('customer')) {
                $customerData = [
                    'first_name' => $data['name'],
                    'last_name' => null,
                    'mobile' => $data['mobile'],
                    'company_name' => $data['company_name'] ?? null,
                    'city' => $customerCity,
                    'notes' => $data['notes'] ?? null,
                    'reservation_tier' => $data['reservation_tier'] ?? $customer?->reservation_tier,
                    'address' => $data['address'] ?? null,
                    'postal_code' => $data['postal_code'] ?? null,
                    'extra_description' => $data['description'] ?? null,
                    'province_id' => $provinceId,
                    'city_id' => $cityId,
                ];

                if ($customer) {
                    $customer->update($customerData);
                    $this->syncCustomerPhones($customer, $data['customer_phone_numbers']);
                } else {
                    $customer = Customer::create($customerData + ['is_active' => true]);
                    $this->syncCustomerPhones($customer, $data['customer_phone_numbers']);
                    app(\App\Services\CustomerOwnership::class)->assignNewCustomerToCreator($customer, $actor);
                }
            } elseif ($customer) {
                $this->deleteCustomerRole($customer);
            }

            if ($types->contains('supplier')) {
                $supplierData = [
                    'name' => $data['name'],
                    'phone' => $data['mobile'],
                    'province' => $province['name'] ?? null,
                    'city' => $city['name'] ?? null,
                    'address' => $data['address'] ?? null,
                    'postal_code' => $data['postal_code'] ?? null,
                    'additional_notes' => $data['description'] ?? null,
                ];

                $supplier ? $supplier->update($supplierData) : Supplier::create($supplierData);
            } elseif ($supplier) {
                $this->deleteSupplierRole($supplier);
            }
        });

        return redirect()->route('persons.index')->with('success', '✅ اطلاعات شخص با موفقیت بروزرسانی شد.');
    }

    public function updateStatus(Request $request, string $personKey)
    {
        $actor = $request->user();
        abort_unless(PersonStatusAccess::allows($actor), 403);

        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $reason = trim((string) $data['reason']);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages([
                'reason' => 'برای تغییر وضعیت، دلیل معتبر با حداقل سه نویسه وارد کنید.',
            ]);
        }

        [$customer] = $this->findPersonByKey($personKey);
        abort_if(! $customer, 404);

        $changed = DB::transaction(function () use ($customer, $data, $reason, $actor): bool {
            $lockedCustomer = Customer::query()
                ->lockForUpdate()
                ->findOrFail($customer->id);

            $oldStatus = $lockedCustomer->is_active ? 'active' : 'inactive';
            $newStatus = $data['status'];

            if ($oldStatus === $newStatus) {
                return false;
            }

            $lockedCustomer->update(['is_active' => $newStatus === 'active']);

            ActivityLogger::logForActor(
                $actor->id,
                'customer_status_changed',
                $lockedCustomer,
                $newStatus === 'active'
                    ? 'فعال‌سازی حساب مشتری'
                    : 'غیرفعال‌سازی حساب مشتری',
                [
                    'customer_id' => $lockedCustomer->id,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'reason' => $reason,
                ]
            );

            return true;
        });

        return redirect()->route('persons.index')->with(
            'success',
            $changed
                ? ($data['status'] === 'active'
                    ? 'حساب مشتری با موفقیت فعال شد.'
                    : 'حساب مشتری با موفقیت غیرفعال شد.')
                : 'وضعیت حساب مشتری از قبل همین مقدار بوده و تغییری ثبت نشد.'
        );
    }

    private function mergePeople(Collection $customers, Collection $suppliers): Collection
    {
        $people = collect();
        $customerPhoneCounts = $customers->countBy(fn ($c) => PhoneNormalizer::normalize((string) $c->mobile));
        $supplierPhoneCounts = $suppliers->countBy(fn ($s) => PhoneNormalizer::normalize((string) $s->phone));
        $ambiguous = fn ($phone) => ($customerPhoneCounts[$phone] ?? 0) > 1 || ($supplierPhoneCounts[$phone] ?? 0) > 1;

        foreach ($customers as $customer) {
            $phone = PhoneNormalizer::normalize((string) $customer->mobile);
            $key = $phone !== '' && ! $ambiguous($phone) ? $phone : 'customer-'.$customer->id;
            $people[$key] = [
                'key' => $key,
                'customer_id' => $customer->id,
                'supplier_id' => null,
                'name' => $customer->display_name,
                'mobile' => $customer->mobile,
                'address' => $customer->address,
                'postal_code' => $customer->postal_code,
                'description' => $customer->extra_description,
                'province_id' => $customer->province_id,
                'city_id' => $customer->city_id,
                'is_customer' => true,
                'is_supplier' => false,
                'updated_at' => $customer->updated_at,
            ];
        }

        foreach ($suppliers as $supplier) {
            $phone = PhoneNormalizer::normalize((string) $supplier->phone);
            $key = $phone !== '' && ! $ambiguous($phone) ? $phone : 'supplier-'.$supplier->id;
            $existing = $people->get($key);

            if ($existing) {
                $people[$key] = [
                    ...$existing,
                    'supplier_id' => $existing['supplier_id'] ?? $supplier->id,
                    'name' => $existing['name'] ?: $supplier->name,
                    'mobile' => $existing['mobile'] ?: $supplier->phone,
                    'address' => $existing['address'] ?: $supplier->address,
                    'postal_code' => $existing['postal_code'] ?: $supplier->postal_code,
                    'description' => $existing['description'] ?: $supplier->additional_notes,
                    'is_supplier' => true,
                    'updated_at' => $existing['updated_at'] && $existing['updated_at']->gte($supplier->updated_at) ? $existing['updated_at'] : $supplier->updated_at,
                ];
                continue;
            }

            $people[$key] = [
                'key' => $key,
                'customer_id' => null,
                'supplier_id' => $supplier->id,
                'name' => $supplier->name,
                'mobile' => $supplier->phone,
                'address' => $supplier->address,
                'postal_code' => $supplier->postal_code,
                'description' => $supplier->additional_notes,
                ...$this->supplierLocationIds($supplier),
                'is_customer' => false,
                'is_supplier' => true,
                'updated_at' => $supplier->updated_at,
            ];
        }

        return $people
            ->values()
            ->sortByDesc(fn (array $person) => $person['updated_at'])
            ->values();
    }

    private function resolveCustomerCityName(?int $provinceId, ?int $cityId, ?string $fallback = null): ?string
    {
        if ($provinceId && $cityId) {
            $city = collect(IranLocations::cities($provinceId))->firstWhere('id', $cityId);
            if (filled($city['name'] ?? null)) {
                return (string) $city['name'];
            }
        }

        $fallback = trim((string) $fallback);

        return $fallback !== '' ? $fallback : null;
    }

    private function syncCustomerPhones(Customer $customer, array $phoneNumbers): void
    {
        $phoneNumbers = array_values(array_unique($phoneNumbers));
        $existing = $customer->phones()->get()->keyBy('phone');

        foreach ($phoneNumbers as $index => $phone) {
            $record = $existing->get($phone);
            if ($record) {
                $record->update(['is_primary' => $index === 0]);
                continue;
            }

            $customer->phones()->create([
                'phone' => $phone,
                'is_primary' => $index === 0,
            ]);
        }

        $customer->phones()->whereNotIn('phone', $phoneNumbers)->delete();
    }

    private function findPersonByKey(string $personKey): array
    {
        if (Str::startsWith($personKey, 'customer-')) {
            return [Customer::find((int) Str::after($personKey, 'customer-')), null];
        }

        if (Str::startsWith($personKey, 'supplier-')) {
            return [null, Supplier::find((int) Str::after($personKey, 'supplier-'))];
        }

        $normalized = PhoneNormalizer::normalize($personKey);
        if ($normalized === '') {
            return [null, null];
        }

        $customer = Customer::query()->orderByDesc('id')->get(['id', 'mobile'])
            ->first(fn (Customer $candidate): bool => PhoneNormalizer::normalize((string) $candidate->mobile) === $normalized);
        $supplier = Supplier::query()->orderByDesc('id')->get(['id', 'phone'])
            ->first(fn (Supplier $candidate): bool => PhoneNormalizer::normalize((string) $candidate->phone) === $normalized);

        return [$customer, $supplier];
    }

    private function deleteCustomerRole(Customer $customer): void
    {
        throw ValidationException::withMessages(['types' => 'نقش مشتری قابل حذف نیست؛ اطلاعات و سوابق مشتری باید حفظ شود.']);
    }

    private function deleteSupplierRole(Supplier $supplier): void
    {
        if ($supplier->purchases()->exists()) {
            throw ValidationException::withMessages(['types' => 'به دلیل وجود خرید ثبت‌شده، امکان حذف نقش تامین‌کننده وجود ندارد.']);
        }

        $supplier->delete();
    }

    private function supplierLocationIds(Supplier $supplier): array
    {
        $province = collect(IranLocations::provinces())->firstWhere('name', $supplier->province);
        $city = collect($province['cities'] ?? [])->firstWhere('name', $supplier->city);

        return [
            'province_id' => $province['id'] ?? null,
            'city_id' => $city['id'] ?? null,
        ];
    }

}
