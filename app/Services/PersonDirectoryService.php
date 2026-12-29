<?php

namespace App\Services;

use App\Support\ArchivedUsers;
use App\Models\Customer;
use App\Support\IranLocations;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

class PersonDirectoryService
{
    public const PER_PAGE = 50;

    public function paginate(array $filters): Paginator
    {
        $paginator = $this->query($filters)
            ->simplePaginate(self::PER_PAGE)
            ->withQueryString();

        $provinceIndex = null;
        $items = $paginator->getCollection()->map(function ($row) use (&$provinceIndex): array {
            $provinceId = $row->customer_province_id ? (int) $row->customer_province_id : null;
            $cityId = $row->customer_city_id ? (int) $row->customer_city_id : null;

            if (! $row->customer_id && $row->supplier_province) {
                $provinceIndex ??= collect(IranLocations::provinces())->keyBy('name');
                $province = $provinceIndex->get($row->supplier_province);
                $provinceId ??= $province ? (int) $province['id'] : null;
                if (! $cityId && $province) {
                    $city = collect($province['cities'] ?? [])->firstWhere('name', $row->supplier_city);
                    $cityId = $city ? (int) $city['id'] : null;
                }
            }

            $isCustomer = (bool) $row->is_customer;

            return [
                'key' => (string) $row->person_key,
                'customer_id' => $row->customer_id !== null ? (int) $row->customer_id : null,
                'supplier_id' => $row->supplier_id !== null ? (int) $row->supplier_id : null,
                'name' => (string) ($row->name ?? ''),
                'mobile' => (string) ($row->mobile ?? ''),
                'address' => (string) ($row->address ?? ''),
                'postal_code' => (string) ($row->postal_code ?? ''),
                'description' => (string) ($row->description ?? ''),
                'province_id' => $provinceId,
                'city_id' => $cityId,
                'is_customer' => $isCustomer,
                'is_supplier' => (bool) $row->is_supplier,
                'is_active' => $isCustomer ? (bool) $row->customer_is_active : null,
                'seller_id' => $row->seller_id !== null ? (int) $row->seller_id : null,
                'owner_name' => (string) ($row->owner_name ?? ''),
                'updated_at' => $row->updated_at,
                'created_at' => $row->created_at,
            ];
        });

        $customerIds = $items->pluck('customer_id')->filter()->unique()->values();
        $customers = collect();

        if ($customerIds->isNotEmpty()) {
            $customers = Customer::query()
                ->select(['id', 'opening_balance', 'company_name', 'city', 'notes', 'reservation_tier'])
                ->withBalance()
                ->with(['phones' => fn ($query) => $query
                    ->select(['id', 'customer_id', 'phone', 'is_primary'])
                    ->orderByDesc('is_primary')
                    ->orderBy('id')])
                ->whereIn('id', $customerIds)
                ->get()
                ->keyBy('id');
        }

        $items = $items->map(function (array $person) use ($customers): array {
            if (! $person['customer_id']) {
                return $person + [
                    'opening_balance' => null,
                    'balance' => null,
                    'balance_status' => null,
                    'balance_status_label' => null,
                    'balance_amount' => null,
                    'company_name' => null,
                    'customer_city' => null,
                    'customer_notes' => null,
                    'reservation_tier' => null,
                    'phones' => [],
                ];
            }

            $customer = $customers->get($person['customer_id']);
            $balance = (int) ($customer?->balance ?? 0);
            $phones = $customer?->phones ?? collect();

            if ($phones->isEmpty() && filled($person['mobile'])) {
                $phones = collect([(object) [
                    'phone' => $person['mobile'],
                    'is_primary' => true,
                ]]);
            }

            $person['opening_balance'] = (int) ($customer?->opening_balance ?? 0);
            $person['balance'] = $balance;
            $person['balance_status'] = $balance > 0 ? 'debt' : ($balance < 0 ? 'credit' : 'settled');
            $person['balance_status_label'] = $balance > 0 ? 'بدهکار' : ($balance < 0 ? 'بستانکار' : 'تسویه');
            $person['balance_amount'] = abs($balance);
            $person['company_name'] = (string) ($customer?->company_name ?? '');
            $person['customer_city'] = (string) ($customer?->city ?? '');
            $person['customer_notes'] = (string) ($customer?->notes ?? '');
            $person['reservation_tier'] = $customer?->reservation_tier;
            $person['phones'] = $phones->map(fn ($phone) => [
                'phone' => (string) $phone->phone,
                'is_primary' => (bool) $phone->is_primary,
            ])->values()->all();

            return $person;
        });

        $paginator->setCollection($items);

        return $paginator;
    }

    private function query(array $filters): Builder
    {
        $driver = DB::connection()->getDriverName();

        // Normalize each source phone once in a derived table. All duplicate
        // counting and matching below use that alias instead of expanding the
        // nested REPLACE/CASE expression repeatedly into the final SQL.
        $customerRawBase = DB::table('customers AS customer_source')
            ->whereNull('customer_source.deleted_at')
            ->select([
                'customer_source.id',
                'customer_source.name',
                'customer_source.first_name',
                'customer_source.last_name',
                'customer_source.mobile',
                'customer_source.company_name',
                'customer_source.city',
                'customer_source.notes',
                'customer_source.reservation_tier',
                'customer_source.opening_balance',
                'customer_source.address',
                'customer_source.postal_code',
                'customer_source.extra_description',
                'customer_source.province_id',
                'customer_source.city_id',
                'customer_source.is_active',
                'customer_source.updated_at',
                'customer_source.created_at',
            ])
            ->selectRaw($this->cleanPhoneSql('customer_source.mobile').' AS clean_phone');

        $customerBase = DB::query()
            ->fromSub($customerRawBase, 'customer_raw')
            ->select('customer_raw.*')
            ->selectRaw($this->canonicalPhoneSql('customer_raw.clean_phone').' AS normalized_phone');

        $supplierRawBase = DB::table('suppliers AS supplier_source')
            ->where(fn ($query) => $query
                ->whereNull('supplier_source.is_inventory_adjustment_source')
                ->orWhere('supplier_source.is_inventory_adjustment_source', false))
            ->select([
                'supplier_source.id',
                'supplier_source.name',
                'supplier_source.phone',
                'supplier_source.address',
                'supplier_source.postal_code',
                'supplier_source.additional_notes',
                'supplier_source.province',
                'supplier_source.city',
                'supplier_source.updated_at',
                'supplier_source.created_at',
            ])
            ->selectRaw($this->cleanPhoneSql('supplier_source.phone').' AS clean_phone');

        $supplierBase = DB::query()
            ->fromSub($supplierRawBase, 'supplier_raw')
            ->select('supplier_raw.*')
            ->selectRaw($this->canonicalPhoneSql('supplier_raw.clean_phone').' AS normalized_phone');

        // These are the only GROUP BY queries: they aggregate one computed
        // normalized-phone column and are compatible with ONLY_FULL_GROUP_BY.
        $customerPhoneCounts = DB::query()
            ->fromSub(clone $customerBase, 'customer_phone_rows')
            ->select('normalized_phone')
            ->selectRaw('COUNT(*) AS phone_count')
            ->groupBy('normalized_phone');

        $supplierPhoneCounts = DB::query()
            ->fromSub(clone $supplierBase, 'supplier_phone_rows')
            ->select('normalized_phone')
            ->selectRaw('COUNT(*) AS phone_count')
            ->groupBy('normalized_phone');

        $concatCustomer = $driver === 'sqlite'
            ? "('customer-' || CAST(customers.id AS TEXT))"
            : "CONCAT('customer-', customers.id)";
        $concatSupplier = $driver === 'sqlite'
            ? "('supplier-' || CAST(suppliers.id AS TEXT))"
            : "CONCAT('supplier-', suppliers.id)";

        $customerName = $driver === 'sqlite'
            ? "COALESCE(NULLIF(customers.name, ''), NULLIF(TRIM(COALESCE(customers.first_name, '') || ' ' || COALESCE(customers.last_name, '')), ''), '')"
            : "COALESCE(NULLIF(customers.name, ''), NULLIF(TRIM(CONCAT(COALESCE(customers.first_name, ''), ' ', COALESCE(customers.last_name, ''))), ''), '')";

        $customerKey = "CASE WHEN customers.normalized_phone <> '' AND COALESCE(customer_phone_counts.phone_count, 0) <= 1 AND COALESCE(supplier_phone_counts.phone_count, 0) <= 1 THEN customers.normalized_phone ELSE {$concatCustomer} END";
        $supplierKey = "CASE WHEN suppliers.normalized_phone <> '' AND COALESCE(customer_phone_counts.phone_count, 0) <= 1 AND COALESCE(supplier_phone_counts.phone_count, 0) <= 1 THEN suppliers.normalized_phone ELSE {$concatSupplier} END";

        $sellerName = ArchivedUsers::nameSql('customer_sellers.id', 'customer_sellers.name');
        $customerRows = DB::query()
            ->fromSub(clone $customerBase, 'customers')
            ->leftJoin('customer_assignments', 'customer_assignments.customer_id', '=', 'customers.id')
            ->leftJoin('users AS customer_sellers', 'customer_sellers.id', '=', 'customer_assignments.seller_id')
            ->leftJoinSub(clone $customerPhoneCounts, 'customer_phone_counts', fn ($join) => $join->on('customer_phone_counts.normalized_phone', '=', 'customers.normalized_phone'))
            ->leftJoinSub(clone $supplierPhoneCounts, 'supplier_phone_counts', fn ($join) => $join->on('supplier_phone_counts.normalized_phone', '=', 'customers.normalized_phone'))
            ->leftJoinSub(clone $supplierBase, 'suppliers', function ($join) {
                $join->on('suppliers.normalized_phone', '=', 'customers.normalized_phone')
                    ->whereRaw("customers.normalized_phone <> ''")
                    ->whereRaw('COALESCE(customer_phone_counts.phone_count, 0) <= 1')
                    ->whereRaw('COALESCE(supplier_phone_counts.phone_count, 0) <= 1');
            })
            ->selectRaw("
                {$customerKey} AS person_key,
                customers.id AS customer_id,
                suppliers.id AS supplier_id,
                {$customerName} AS customer_name,
                suppliers.name AS supplier_name,
                customers.mobile AS customer_mobile,
                customers.company_name AS customer_company_name,
                customers.city AS customer_city,
                customers.notes AS customer_notes,
                customers.reservation_tier AS reservation_tier,
                customers.opening_balance AS opening_balance,
                suppliers.phone AS supplier_phone,
                customers.address AS customer_address,
                suppliers.address AS supplier_address,
                customers.postal_code AS customer_postal_code,
                suppliers.postal_code AS supplier_postal_code,
                customers.extra_description AS customer_description,
                suppliers.additional_notes AS supplier_description,
                customers.province_id AS customer_province_id,
                customers.city_id AS customer_city_id,
                suppliers.province AS supplier_province,
                suppliers.city AS supplier_city,
                customers.is_active AS customer_is_active,
                customer_assignments.seller_id AS seller_id,
                {$sellerName} AS seller_name,
                1 AS is_customer,
                CASE WHEN suppliers.id IS NULL THEN 0 ELSE 1 END AS is_supplier,
                customers.normalized_phone AS normalized_phone,
                CASE WHEN suppliers.updated_at IS NULL OR customers.updated_at >= suppliers.updated_at THEN customers.updated_at ELSE suppliers.updated_at END AS updated_at,
                CASE WHEN suppliers.created_at IS NULL OR customers.created_at >= suppliers.created_at THEN customers.created_at ELSE suppliers.created_at END AS created_at,
                COALESCE(NULLIF({$customerName}, ''), NULLIF(suppliers.name, ''), '') AS name,
                COALESCE(NULLIF(customers.mobile, ''), NULLIF(suppliers.phone, ''), '') AS mobile,
                COALESCE(NULLIF(customers.address, ''), NULLIF(suppliers.address, ''), '') AS address,
                COALESCE(NULLIF(customers.postal_code, ''), NULLIF(suppliers.postal_code, ''), '') AS postal_code,
                COALESCE(NULLIF(customers.extra_description, ''), NULLIF(suppliers.additional_notes, ''), '') AS description
            ");

        $supplierRows = DB::query()
            ->fromSub(clone $supplierBase, 'suppliers')
            ->leftJoinSub(clone $customerPhoneCounts, 'customer_phone_counts', fn ($join) => $join->on('customer_phone_counts.normalized_phone', '=', 'suppliers.normalized_phone'))
            ->leftJoinSub(clone $supplierPhoneCounts, 'supplier_phone_counts', fn ($join) => $join->on('supplier_phone_counts.normalized_phone', '=', 'suppliers.normalized_phone'))
            ->where(function ($query) {
                // Empty phones are never merge keys. Keep them as independent
                // supplier records, as well as all ambiguous duplicate phones.
                $query->where('suppliers.normalized_phone', '')
                    ->orWhereNull('customer_phone_counts.phone_count')
                    ->orWhere('customer_phone_counts.phone_count', '>', 1)
                    ->orWhere('supplier_phone_counts.phone_count', '>', 1);
            })
            ->selectRaw("
                {$supplierKey} AS person_key,
                NULL AS customer_id,
                suppliers.id AS supplier_id,
                NULL AS customer_name,
                suppliers.name AS supplier_name,
                NULL AS customer_mobile,
                NULL AS customer_company_name,
                NULL AS customer_city,
                NULL AS customer_notes,
                NULL AS reservation_tier,
                NULL AS opening_balance,
                suppliers.phone AS supplier_phone,
                NULL AS customer_address,
                suppliers.address AS supplier_address,
                NULL AS customer_postal_code,
                suppliers.postal_code AS supplier_postal_code,
                NULL AS customer_description,
                suppliers.additional_notes AS supplier_description,
                NULL AS customer_province_id,
                NULL AS customer_city_id,
                suppliers.province AS supplier_province,
                suppliers.city AS supplier_city,
                NULL AS customer_is_active,
                NULL AS seller_id,
                NULL AS seller_name,
                0 AS is_customer,
                1 AS is_supplier,
                suppliers.normalized_phone AS normalized_phone,
                suppliers.updated_at AS updated_at,
                suppliers.created_at AS created_at,
                COALESCE(NULLIF(suppliers.name, ''), '') AS name,
                COALESCE(NULLIF(suppliers.phone, ''), '') AS mobile,
                COALESCE(NULLIF(suppliers.address, ''), '') AS address,
                COALESCE(NULLIF(suppliers.postal_code, ''), '') AS postal_code,
                COALESCE(NULLIF(suppliers.additional_notes, ''), '') AS description
            ");

        $query = DB::query()
            ->fromSub($customerRows->unionAll($supplierRows), 'people')
            ->select('people.*');

        $role = $filters['role'] ?? '';
        if ($role === 'customer') {
            $query->where('is_customer', 1);
        } elseif ($role === 'supplier') {
            $query->where('is_supplier', 1);
        } elseif ($role === 'both') {
            $query->where('is_customer', 1)->where('is_supplier', 1);
        }

        if (($filters['status'] ?? '') === 'active') {
            $query->where('is_customer', 1)->where('customer_is_active', 1);
        } elseif (($filters['status'] ?? '') === 'inactive') {
            $query->where('is_customer', 1)->where('customer_is_active', 0);
        }

        $sellerFilter = (string) ($filters['seller_id'] ?? '');
        if ($sellerFilter === 'unassigned') {
            $query->where('is_customer', 1)->whereNull('seller_id');
        } elseif ($sellerFilter !== '' && ctype_digit($sellerFilter)) {
            $query->where('is_customer', 1)->where('seller_id', (int) $sellerFilter);
        }

        $balanceStatus = (string) ($filters['balance_status'] ?? '');
        if (in_array($balanceStatus, ['debt', 'credit', 'settled'], true)) {
            $query->leftJoinSub($this->customerBalancesQuery(), 'customer_balances', function ($join) {
                $join->on('customer_balances.id', '=', 'people.customer_id');
            })->where('is_customer', 1);

            $operator = match ($balanceStatus) {
                'debt' => '>',
                'credit' => '<',
                default => '=',
            };

            $query->where('customer_balances.balance', $operator, 0);
        }

        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            $normalizedTerm = strtr($term, ['ي' => 'ی', 'ك' => 'ک']);
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $normalizedTerm).'%';
            $phone = PhoneNormalizer::normalize($term);

            $query->where(function ($where) use ($like, $phone) {
                $where->whereRaw("REPLACE(REPLACE(name, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$like])
                    ->orWhereRaw("REPLACE(REPLACE(COALESCE(customer_name, ''), 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$like])
                    ->orWhereRaw("REPLACE(REPLACE(COALESCE(supplier_name, ''), 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$like])
                    ->orWhereRaw("REPLACE(REPLACE(COALESCE(customer_company_name, ''), 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$like])
                    ->orWhereRaw("REPLACE(REPLACE(COALESCE(customer_city, ''), 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$like])
                    ->orWhereRaw("REPLACE(REPLACE(COALESCE(customer_notes, ''), 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$like])
                    ->orWhereRaw("REPLACE(REPLACE(address, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$like])
                    ->orWhereRaw("REPLACE(REPLACE(description, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$like]);
                if ($phone !== '') {
                    $where->orWhere('normalized_phone', 'like', '%'.$phone.'%')
                        ->orWhereExists(function ($phones) use ($phone) {
                            $phones->selectRaw('1')
                                ->from('customer_phones')
                                ->whereColumn('customer_phones.customer_id', 'people.customer_id')
                                ->where('customer_phones.phone', 'like', '%'.$phone.'%');
                        });
                }
            });
        }

        return match ($filters['sort'] ?? 'updated') {
            'created' => $query->orderByDesc('created_at')->orderBy('person_key'),
            'oldest' => $query->orderBy('updated_at')->orderBy('person_key'),
            'name' => $query->orderBy('name')->orderBy('person_key'),
            default => $query->orderByDesc('updated_at')->orderBy('person_key'),
        };
    }

    private function customerBalancesQuery(): Builder
    {
        $balances = Customer::query()
            ->select(['customers.id', 'customers.opening_balance'])
            ->withBalance()
            ->toBase();

        return DB::query()
            ->fromSub($balances, 'customer_balance_rows')
            ->select('customer_balance_rows.id')
            ->selectRaw('(
                COALESCE(customer_balance_rows.opening_balance, 0)
                + COALESCE(customer_balance_rows.debit_sum, 0)
                - COALESCE(customer_balance_rows.credit_sum, 0)
            ) AS balance');
    }

    private function cleanPhoneSql(string $column): string
    {
        $expression = "COALESCE({$column}, '')";
        $digits = [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ];

        foreach ($digits as $from => $to) {
            $expression = "REPLACE({$expression}, '{$from}', '{$to}')";
        }

        foreach ([' ', '-', '+', '(', ')', '.', '/', ','] as $separator) {
            $expression = "REPLACE({$expression}, '{$separator}', '')";
        }

        return $expression;
    }

    private function canonicalPhoneSql(string $column): string
    {
        $withoutCountryCode = "CASE WHEN SUBSTR({$column}, 1, 4) = '0098' THEN SUBSTR({$column}, 5) WHEN SUBSTR({$column}, 1, 2) = '98' THEN SUBSTR({$column}, 3) ELSE {$column} END";
        $localMobile = DB::connection()->getDriverName() === 'sqlite'
            ? "('0' || {$withoutCountryCode})"
            : "CONCAT('0', {$withoutCountryCode})";

        return "CASE WHEN LENGTH({$withoutCountryCode}) = 10 AND SUBSTR({$withoutCountryCode}, 1, 1) = '9' THEN {$localMobile} ELSE {$withoutCountryCode} END";
    }
}
