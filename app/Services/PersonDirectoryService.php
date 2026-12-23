<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Supplier;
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

            if ((! $provinceId || ! $cityId) && $row->supplier_province) {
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
                'is_active' => $isCustomer ? (bool) $row->is_active : null,
                'seller_id' => $row->seller_id !== null ? (int) $row->seller_id : null,
                'owner_name' => (string) ($row->owner_name ?? ''),
                'updated_at' => $row->updated_at,
                'created_at' => $row->created_at,
            ];
        });

        $paginator->setCollection($items);

        return $paginator;
    }

    private function query(array $filters): Builder
    {
        $driver = DB::connection()->getDriverName();
        $customerPhone = $this->normalizedPhoneSql('customers.mobile');
        $supplierPhone = $this->normalizedPhoneSql('suppliers.phone');
        $customerPhoneCounts = DB::table('customers')
            ->whereNull('customers.deleted_at')
            ->selectRaw("{$customerPhone} AS normalized_phone, COUNT(*) AS phone_count")
            ->groupByRaw($customerPhone);
        $supplierPhoneCounts = DB::table('suppliers')
            ->where(fn ($query) => $query->whereNull('is_inventory_adjustment_source')->orWhere('is_inventory_adjustment_source', false))
            ->selectRaw("{$supplierPhone} AS normalized_phone, COUNT(*) AS phone_count")
            ->groupByRaw($supplierPhone);

        $concat = $driver === 'sqlite'
            ? "('customer-' || CAST(customers.id AS TEXT))"
            : "CONCAT('customer-', customers.id)";
        $supplierConcat = $driver === 'sqlite'
            ? "('supplier-' || CAST(suppliers.id AS TEXT))"
            : "CONCAT('supplier-', suppliers.id)";
        $customerKey = "CASE WHEN ({$customerPhone}) <> '' AND COALESCE(customer_phone_counts.phone_count, 0) <= 1 AND COALESCE(supplier_phone_counts.phone_count, 0) <= 1 THEN ({$customerPhone}) ELSE {$concat} END";
        $supplierKey = "CASE WHEN ({$supplierPhone}) <> '' AND COALESCE(customer_phone_counts.phone_count, 0) <= 1 AND COALESCE(supplier_phone_counts.phone_count, 0) <= 1 THEN ({$supplierPhone}) ELSE {$supplierConcat} END";
        $customerName = $driver === 'sqlite'
            ? "COALESCE(NULLIF(customers.name, ''), NULLIF(TRIM(COALESCE(customers.first_name, '') || ' ' || COALESCE(customers.last_name, '')), ''), '')"
            : "COALESCE(NULLIF(customers.name, ''), NULLIF(TRIM(CONCAT(COALESCE(customers.first_name, ''), ' ', COALESCE(customers.last_name, ''))), ''), '')";

        $customerRows = DB::table('customers')
            ->leftJoin('customer_assignments', 'customer_assignments.customer_id', '=', 'customers.id')
            ->leftJoin('users AS customer_sellers', 'customer_sellers.id', '=', 'customer_assignments.seller_id')
            ->leftJoinSub($customerPhoneCounts, 'customer_phone_counts', fn ($join) => $join->on('customer_phone_counts.normalized_phone', '=', DB::raw($customerPhone)))
            ->leftJoinSub($supplierPhoneCounts, 'supplier_phone_counts', fn ($join) => $join->on('supplier_phone_counts.normalized_phone', '=', DB::raw($customerPhone)))
            ->whereNull('customers.deleted_at')
            ->selectRaw("
                {$customerKey} AS person_key,
                customers.id AS customer_id,
                NULL AS supplier_id,
                {$customerName} AS customer_name,
                NULL AS supplier_name,
                customers.mobile AS customer_mobile,
                NULL AS supplier_phone,
                customers.address AS customer_address,
                NULL AS supplier_address,
                customers.postal_code AS customer_postal_code,
                NULL AS supplier_postal_code,
                customers.extra_description AS customer_description,
                NULL AS supplier_description,
                customers.province_id AS customer_province_id,
                customers.city_id AS customer_city_id,
                NULL AS supplier_province,
                NULL AS supplier_city,
                customers.is_active AS customer_is_active,
                customer_assignments.seller_id AS seller_id,
                customer_sellers.name AS seller_name,
                1 AS is_customer,
                0 AS is_supplier,
                {$customerPhone} AS normalized_phone,
                customers.updated_at AS updated_at,
                customers.created_at AS created_at
            ");

        $supplierRows = DB::table('suppliers')
            ->leftJoinSub($customerPhoneCounts, 'customer_phone_counts', fn ($join) => $join->on('customer_phone_counts.normalized_phone', '=', DB::raw($supplierPhone)))
            ->leftJoinSub($supplierPhoneCounts, 'supplier_phone_counts', fn ($join) => $join->on('supplier_phone_counts.normalized_phone', '=', DB::raw($supplierPhone)))
            ->where(fn ($query) => $query->whereNull('suppliers.is_inventory_adjustment_source')->orWhere('suppliers.is_inventory_adjustment_source', false))
            ->selectRaw("
                {$supplierKey} AS person_key,
                NULL AS customer_id,
                suppliers.id AS supplier_id,
                NULL AS customer_name,
                suppliers.name AS supplier_name,
                NULL AS customer_mobile,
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
                {$supplierPhone} AS normalized_phone,
                suppliers.updated_at AS updated_at,
                suppliers.created_at AS created_at
            ");

        $union = $customerRows->unionAll($supplierRows);

        $grouped = DB::query()->fromSub($union, 'person_rows')
            ->selectRaw("
                person_key,
                MAX(customer_id) AS customer_id,
                MAX(supplier_id) AS supplier_id,
                MAX(customer_name) AS customer_name,
                MAX(supplier_name) AS supplier_name,
                COALESCE(MAX(NULLIF(customer_name, '')), MAX(NULLIF(supplier_name, '')), '') AS name,
                COALESCE(MAX(NULLIF(customer_mobile, '')), MAX(NULLIF(supplier_phone, '')), '') AS mobile,
                COALESCE(MAX(NULLIF(customer_address, '')), MAX(NULLIF(supplier_address, '')), '') AS address,
                COALESCE(MAX(NULLIF(customer_postal_code, '')), MAX(NULLIF(supplier_postal_code, '')), '') AS postal_code,
                COALESCE(MAX(NULLIF(customer_description, '')), MAX(NULLIF(supplier_description, '')), '') AS description,
                MAX(customer_province_id) AS customer_province_id,
                MAX(customer_city_id) AS customer_city_id,
                MAX(supplier_province) AS supplier_province,
                MAX(supplier_city) AS supplier_city,
                MAX(customer_is_active) AS is_active,
                MAX(seller_id) AS seller_id,
                MAX(seller_name) AS owner_name,
                MAX(is_customer) AS is_customer,
                MAX(is_supplier) AS is_supplier,
                MAX(normalized_phone) AS normalized_phone,
                MAX(updated_at) AS updated_at,
                MAX(created_at) AS created_at
            ")
            ->groupBy('person_key');

        $query = DB::query()->fromSub($grouped, 'people')->select('people.*');

        $role = $filters['role'] ?? '';
        if ($role === 'customer') {
            $query->where('is_customer', 1);
        } elseif ($role === 'supplier') {
            $query->where('is_supplier', 1);
        } elseif ($role === 'both') {
            $query->where('is_customer', 1)->where('is_supplier', 1);
        }

        if (($filters['status'] ?? '') === 'active') {
            $query->where('is_customer', 1)->where('is_active', 1);
        } elseif (($filters['status'] ?? '') === 'inactive') {
            $query->where('is_customer', 1)->where('is_active', 0);
        }

        $sellerFilter = (string) ($filters['seller_id'] ?? '');
        if ($sellerFilter === 'unassigned') {
            $query->where('is_customer', 1)->whereNull('seller_id');
        } elseif ($sellerFilter !== '' && ctype_digit($sellerFilter)) {
            $query->where('is_customer', 1)->where('seller_id', (int) $sellerFilter);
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
                    ->orWhereRaw("REPLACE(REPLACE(mobile, 'ي', 'ی'), 'ك', 'ک') LIKE ?", [$like]);
                if ($phone !== '') {
                    $where->orWhere('normalized_phone', 'like', '%'.$phone.'%');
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

    private function normalizedPhoneSql(string $column): string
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

        $withoutCountryCode = "CASE WHEN SUBSTR({$expression}, 1, 4) = '0098' THEN SUBSTR({$expression}, 5) WHEN SUBSTR({$expression}, 1, 2) = '98' THEN SUBSTR({$expression}, 3) ELSE {$expression} END";
        $localMobile = DB::connection()->getDriverName() === 'sqlite'
            ? "('0' || {$withoutCountryCode})"
            : "CONCAT('0', {$withoutCountryCode})";

        return "CASE WHEN LENGTH({$withoutCountryCode}) = 10 AND SUBSTR({$withoutCountryCode}, 1, 1) = '9' THEN {$localMobile} ELSE {$withoutCountryCode} END";
    }
}
