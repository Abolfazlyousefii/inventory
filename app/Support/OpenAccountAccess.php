<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class OpenAccountAccess
{
    private const TABLE = 'sales_open_account_permissions';

    public static function canManage(?User $user): bool
    {
        return $user && $user->is_active && $user->can_access_erp
            && SalesWorkflow::enabled()
            && in_array($user->getKey(), config('sales_workflow.open_account_manager_ids', []), true)
            && ! AccountStatementAccess::readOnly($user)
            && Schema::hasTable(self::TABLE);
    }

    private static function decisions(int $customerId): Builder
    {
        return DB::table(self::TABLE)->where('customer_id', $customerId)->latest('id');
    }

    public static function history(Customer $customer): Collection
    {
        $decisions = self::decisions($customer->id)->limit(5)->get();
        $names = User::whereKey($decisions->pluck('changed_by'))->get(['id', 'name'])->pluck('name', 'id');

        return $decisions->each(function ($decision) use ($names) {
            $decision->actor = $names->get($decision->changed_by);
        });
    }

    /** In approval transactions, serialize both the customer and its latest decision with revocations. */
    public static function allowed(?int $customerId, bool $lock = false): bool
    {
        if (! $customerId || ! SalesWorkflow::enabled() || ! Schema::hasTable(self::TABLE)) {
            return false;
        }

        $customer = Customer::active()->whereKey($customerId);
        $decisions = self::decisions($customerId);
        if ($lock) {
            $customer->lockForUpdate();
            $decisions->lockForUpdate();
        }

        return $customer->first(['id']) && (bool) $decisions->value('allowed');
    }

    public static function setAllowed(Customer $customer, User $actor, bool $allowed, ?int $expectedVersion = null): void
    {
        abort_unless(self::canManage($actor), 403);

        DB::transaction(function () use ($customer, $actor, $allowed, $expectedVersion) {
            // The customer exists even on the first grant, when there is no decision row to lock yet.
            $current = Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail(['id', 'is_active']);
            $last = self::decisions($current->id)->lockForUpdate()->first();
            if ($expectedVersion !== null && $expectedVersion !== (int) ($last->id ?? 0)) {
                throw ValidationException::withMessages(['version' => 'وضعیت مجوز تغییر کرده است. آخرین وضعیت را بررسی کنید.']);
            }
            if ($allowed && ! $current->is_active) {
                throw ValidationException::withMessages(['allowed' => 'مجوز فروش حساب‌باز فقط برای مشتری فعال قابل ثبت است.']);
            }
            if ((bool) ($last->allowed ?? false) === $allowed) {
                return;
            }

            DB::table(self::TABLE)->insert([
                'customer_id' => $current->id, 'changed_by' => $actor->id,
                'allowed' => $allowed, 'created_at' => now(),
            ]);
        }, 3);
    }
}
