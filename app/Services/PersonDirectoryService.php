<?php

namespace App\Services;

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

        $paginator->setCollection($items);

        return $paginator;
    }

    private function query(array $filters): Builder
    {
        $driver = DB::connection()->getDriverName();
        $customerPhone = $this->normalizedPhoneSql('customers.mobile');
        $supplierPhone = $this->normalizedPhoneSql('suppliers.phone');

        // Use scalar counts instead of GROUP BY derived tables. This keeps the
        // directory compatible with MySQL ONLY_FULL_GROUP_BY and distinguishes
        // ambiguous phone numbers without merging unrelated accounts.
        $customerCountForCustomer = $this->phoneCountSubquery(
            'customers',
            'phone_customer',
            'phone_customer.mobile',
            $customerPhone,
            'phone_customer.deleted_at IS NULL'
        );
        $supplierCountForCustomer = $this->phoneCountSubquery(
            'suppliers',
            'phone_supplier',
            'phone_supplier.phone',
            $customerPhone,
            '(phone_supplier.is_inventory_adjustment_source IS NULL OR phone_supplier.is_inventory_adjustment_source = 0)'
        );
        $customerCountForSupplier = $this->phoneCountSubquery(
            'customers',
            'phone_customer_for_supplier',
            'phone_customer_for_supplier.mobile',
            $supplierPhone,
            'phone_customer_for_supplier.deleted_at IS NULL'
        );
        $supplierCountForSupplier = $this->phoneCountSubquery(
            'suppliers',
            'phone_supplier_for_supplier',
            'phone_supplier_for_supplier.phone',
            $supplierPhone,
            '(phone_supplier_for_supplier.is_inventory_adjustment_source IS NULL OR phone_supplier_for_supplier.is_inventory_adjustment_source = 0)'
        );

        $concatCustomer = $driver === 'sqlite'
            ? "('customer-' || CAST(customers.id AS TEXT))"
            : "CONCAT('customer-', customers.id)";
        $concatSupplier = $driver === 'sqlite'
            ? "('supplier-' || CAST(suppliers.id AS TEXT))"
            : "CONCAT('supplier-', suppliers.id)";

        $customerKey = "CASE WHEN ({$customerPhone}) <> '' AND ({$customerCountForCustomer}) <= 1 AND ({$supplierCountForCustomer}) <= 1 THEN ({$customerPhone}) ELSE {$concatCustomer} END";
        $supplierKey = "CASE WHEN ({$supplierPhone}) <> '' AND ({$customerCountForSupplier}) <= 1 AND ({$supplierCountForSupplier}) <= 1 THEN ({$supplierPhone}) ELSE {$concatSupplier} END";

        $customerName = $driver === 'sqlite'
            ? "COALESCE(NULLIF(customers.name, ''), NULLIF(TRIM(COALESCE(customers.first_name, '') || ' ' || COALESCE(customers.last_name, '')), ''), '')"
            : "COALESCE(NULLIF(customers.name, ''), NULLIF(TRIM(CONCAT(COALESCE(customers.first_name, ''), ' ', COALESCE(customers.last_name, ''))), ''), '')";

        $customerRows = DB::table('customers')
            ->leftJoin('customer_assignments', 'customer_assignments.customer_id', '=', 'customers.id')
            ->leftJoin('users AS customer_sellers', 'customer_sellers.id', '=', 'customer_assignments.seller_id')
            ->leftJoin('suppliers', function ($join) use (
                $customerPhone,
                $supplierPhone,
                $customerCountForCustomer,
                $supplierCountForCustomer
            ) {
                $join->on(DB::raw($supplierPhone), '=', DB::raw($customerPhone))
                    ->whereRaw("({$customerPhone}) <> ''")
                    ->whereRaw("({$customerCountForCustomer}) = 1")
                    ->whereRaw("({$supplierCountForCustomer}) = 1")
                    ->whereRaw('(suppliers.is_inventory_adjustment_source IS NULL OR suppliers.is_inventory_adjustment_source = 0)');
            })
            ->whereNull('customers.deleted_at')
            ->selectRaw("
                {$customerKey} AS person_key,
                customers.id AS customer_id,
                suppliers.id AS supplier_id,
                {$customerName} AS customer_name,
                suppliers.name AS supplier_name,
                customers.mobile AS customer_mobile,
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
                customer_sellers.name AS seller_name,
                1 AS is_customer,
                CASE WHEN suppliers.id IS NULL THEN 0 ELSE 1 END AS is_supplier,
                {$customerPhone} AS normalized_phone,
                CASE WHEN suppliers.updated_at > customers.updated_at THEN suppliers.updated_at ELSE customers.updated_at END AS updated_at,
                CASE WHEN suppliers.created_at > customers.created_at THEN suppliers.created_at ELSE customers.created_at END AS created_at,
                COALESCE(NULLIF({$customerName}, ''), NULLIF(suppliers.name, ''), '') AS name,
                COALESCE(NULLIF(customers.mobile, ''), NULLIF(suppliers.phone, ''), '') AS mobile,
                COALESCE(NULLIF(customers.address, ''), NULLIF(suppliers.address, ''), '') AS address,
                COALESCE(NULLIF(customers.postal_code, ''), NULLIF(suppliers.postal_code, ''), '') AS postal_code,
                COALESCE(NULLIF(customers.extra_description, ''), NULLIF(suppliers.additional_notes, ''), '') AS description
            ");

        $supplierRows = DB::table('suppliers')
            ->where(fn ($query) => $query->whereNull('suppliers.is_inventory_adjustment_source')->orWhere('suppliers.is_inventory_adjustment_source', false))
            ->whereNotExists(function ($query) use (
                $customerPhone,
                $supplierPhone,
                $customerCountForSupplier,
                $supplierCountForSupplier
            ) {
                $linkedCustomerPhone = $this->normalizedPhoneSql('linked_customer.mobile');

                $query->selectRaw('1')
                    ->from('customers AS linked_customer')
                    ->whereNull('linked_customer.deleted_at')
                    ->whereRaw("({$supplierPhone}) <> ''")
                    ->whereRaw("({$linkedCustomerPhone}) = ({$supplierPhone})")
                    ->whereRaw("({$customerCountForSupplier}) = 1")
                    ->whereRaw("({$supplierCountForSupplier}) = 1");
            })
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
                suppliers.created_at AS created_at,
                COALESCE(NULLIF(suppliers.name, ''), '') AS name,
                COALESCE(NULLIF(suppliers.phone, ''), '') AS mobile,
                COALESCE(NULLIF(suppliers.address, ''), '') AS address,
                COALESCE(NULLIF(suppliers.postal_code, ''), '') AS postal_code,
                COALESCE(NULLIF(suppliers.additional_notes, ''), '') AS description
            ");

        $union = $customerRows->unionAll($supplierRows);
        $query = DB::query()->fromSub($union, 'people')->select('people.*');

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

        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            $normalizedTerm = strtr($term, ['ي' => 'ی', 'ك' => 'ک']);
            $like = '%'.str_replace(['%', '_'], ['\\\\%', '\\\\_'], $normalizedTerm).'%';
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

    private function phoneCountSubquery(
        string $table,
        string $alias,
        string $phoneColumn,
        string $outerPhoneExpression,
        string $constraints
    ): string {
        $normalizedPhone = $this->normalizedPhoneSql($phoneColumn);

        return "(SELECT COUNT(*) FROM {$table} AS {$alias} WHERE {$constraints} AND ({$normalizedPhone}) = ({$outerPhoneExpression}))";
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
