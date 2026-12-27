<?php

namespace App\Support;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DiamondCustomers
{
    public static function ready(): bool
    {
        return SalesWorkflow::enabled() && Schema::hasColumn('sales_credit_policies', 'manager_note');
    }

    /** The last grant is the sole source of membership, including revocations and re-entry. */
    public static function members(): Builder
    {
        $latest = DB::table('sales_open_account_permissions')
            ->selectRaw('MAX(id) AS id, customer_id')->groupBy('customer_id');

        return Customer::query()
            ->joinSub($latest, 'last_grant', 'last_grant.customer_id', '=', 'customers.id')
            ->join('sales_open_account_permissions as grant_state', 'grant_state.id', '=', 'last_grant.id')
            ->where('grant_state.allowed', true)
            ->leftJoin('sales_credit_policies as p', 'p.customer_id', '=', 'customers.id');
    }

    /** Order review only. Never copy this private note to sales terms, history or print data. */
    public static function forSalesManager(int $customerId): ?array
    {
        if (!$customerId || !self::ready() || !Schema::hasTable('sales_open_account_permissions')) {
            return null;
        }
        $member = self::members()->whereKey($customerId)->where('customers.is_active', true)
            ->first(['customers.id', 'p.manager_note']);

        return $member ? ['note' => $member->manager_note] : null;
    }
}
