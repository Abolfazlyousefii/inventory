<?php

namespace App\Services;

use App\Support\ArchivedUsers;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Builder as Customers;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Keep each customer and supplier book independent, even when phones or IDs match. */
final class PersonAccountDirectory
{
    public const STATUSES = ['debtor' => 'بدهکاران', 'creditor' => 'بستانکاران', 'settled' => 'تسویه‌شده‌ها'];

    public function __construct(
        private AccountStatementPresentationService $customers,
        private PersonAccountStatementService $people,
    ) {}

    private function entries(string $role): Builder
    {
        if ($role === 'supplier') {
            return $this->people->supplierDirectoryEntries();
        }

        return $this->customers->datedLedgers()->effectiveForBalance()
            ->select('customer_ledgers.*', 'customer_id as account_id')->selectRaw('0 AS source_order')->toBase();
    }

    private function movements(string $role, array $range): Builder
    {
        $query = DB::query()->fromSub($this->entries($role), 'lines')
            ->select('account_id')->groupBy('account_id');
        if ($range['to']) {
            $query->where('statement_date', '<=', $range['to']);
        }
        // Earlier movements contribute to opening only. A bounded report requires activity in the period.
        $period = $range['from'] ? 'statement_date >= ?' : '1 = 1';
        $params = $range['from'] ? [$range['from']] : [];
        return $query
            ->selectRaw("SUM(CASE WHEN {$period} THEN 0 WHEN type = 'debit' THEN amount WHEN type = 'credit' THEN -amount ELSE 0 END) AS prior_net", $params)
            ->selectRaw("SUM(CASE WHEN {$period} AND type = 'debit' THEN amount ELSE 0 END) AS period_debit", $params)
            ->selectRaw("SUM(CASE WHEN {$period} AND type = 'credit' THEN amount ELSE 0 END) AS period_credit", $params)
            ->selectRaw("COUNT(CASE WHEN {$period} THEN 1 END) AS document_count", $params)
            ->selectRaw("MAX(CASE WHEN {$period} THEN statement_date END) AS last_document", $params);
    }

    public function query(Customers $customers, array $filters, array $range, ?string $sort, string $direction): Builder
    {
        $role = $filters['role'] ?? '';
        $books = [];
        if ($role !== 'supplier') {
            $fullName = DB::getDriverName() === 'sqlite'
                ? "TRIM(COALESCE(c.first_name, '') || ' ' || COALESCE(c.last_name, ''))"
                : "TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(c.last_name, '')))";
            $sellerName = ArchivedUsers::nameSql('u.id', 'u.name');
            $books['customer'] = DB::query()->fromSub($customers->toBase(), 'c')
                ->leftJoin('customer_assignments as a', 'a.customer_id', '=', 'c.id')
                ->leftJoin('users as u', 'u.id', '=', 'a.seller_id')
                ->leftJoin('cities as city', 'city.id', '=', 'c.city_id')
                ->when($filters['seller_id'] ?? null, fn ($q, $id) => $q->where('a.seller_id', $id))
                ->selectRaw("c.id, COALESCE(NULLIF(c.name, ''), NULLIF({$fullName}, ''), c.mobile) AS display_name,
                    c.mobile, 'customer' AS account_role, {$sellerName} AS seller_name, city.name AS city, COALESCE(c.opening_balance, 0) AS initial_balance");
        }
        if ($role !== 'customer') {
            $supplierSource = Supplier::query()
                ->where(fn ($query) => $query->whereNull('is_inventory_adjustment_source')->orWhere('is_inventory_adjustment_source', false));
            $q = $filters['q'] ?? '';
            if ($q !== '') {
                $latin = strtr($q, array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789')));
                $name = strtr($latin, ['ي' => 'ی', 'ك' => 'ک']);
                $phone = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";
                $supplierSource->where(function ($query) use ($q, $name, $latin, $phone) {
                    $query->where('name', 'like', '%'.$q.'%')->orWhereRaw("REPLACE(REPLACE(name, 'ي', 'ی'), 'ك', 'ک') LIKE ?", ['%'.$name.'%'])
                        ->orWhere('phone', 'like', '%'.$q.'%')->orWhereRaw($phone.' LIKE ?', ['%'.$latin.'%'])
                        ->orWhere('city', 'like', '%'.$q.'%')->orWhere('id', $latin);
                });
            }
            $books['supplier'] = $supplierSource->selectRaw("id, name AS display_name, phone AS mobile,
                'supplier' AS account_role, NULL AS seller_name, city, 0 AS initial_balance")->toBase();
        }

        $union = null;
        foreach ($books as $kind => $book) {
            $rows = DB::query()->fromSub($book, 'b')
                ->leftJoinSub($this->movements($kind, $range), 'm', 'm.account_id', '=', 'b.id')
                ->when($range['from'] || $range['to'], fn ($q) => $q->where('m.document_count', '>', 0))
                ->selectRaw('b.*, b.initial_balance + COALESCE(m.prior_net, 0) AS opening,
                    COALESCE(m.period_debit, 0) AS period_debit, COALESCE(m.period_credit, 0) AS period_credit,
                    COALESCE(m.document_count, 0) AS document_count, m.last_document');
            $union = $union ? $union->unionAll($rows) : $rows;
        }
        $balances = DB::query()->fromSub($union, 'books')
            ->selectRaw('books.*, opening + period_debit - period_credit AS balance');
        $query = DB::query()->fromSub($balances, 'directory')->select('directory.*')
            ->selectRaw('CASE WHEN balance > 0 THEN balance ELSE 0 END AS debt')
            ->selectRaw('CASE WHEN balance < 0 THEN -balance ELSE 0 END AS credit');
        if (isset($filters['status'])) {
            $query->where('balance', ['debtor' => '>', 'creditor' => '<', 'settled' => '='][$filters['status']], 0);
        }
        $column = ['name'=>'display_name', 'mobile'=>'mobile', 'debt'=>'debt', 'credit'=>'credit', 'status'=>'balance'][$sort] ?? null;
        if ($column) $query->orderBy($column, $direction);
        return $query->orderByDesc('id')->orderBy('account_role');
    }

    public function documents(Collection $accounts, array $range): Collection
    {
        $documents = collect();
        foreach ($accounts->groupBy('account_role') as $role => $group) {
            $rows = DB::query()->fromSub($this->entries($role), 'd')
                ->whereIntegerInRaw('account_id', $group->pluck('id'))
                ->when($range['from'], fn ($q, $date) => $q->where('statement_date', '>=', $date))
                ->when($range['to'], fn ($q, $date) => $q->where('statement_date', '<=', $date))
                ->orderBy('account_id')->orderBy('statement_date')->orderBy('created_at')->orderBy('source_order')->orderBy('id')
                ->get(['account_id','id','type','amount','statement_date','created_at','reference_type','reference_id','note']);
            $documents->put($role, $rows->groupBy('account_id'));
        }
        return $documents;
    }
}
