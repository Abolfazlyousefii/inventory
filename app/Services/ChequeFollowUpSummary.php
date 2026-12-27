<?php

namespace App\Services;

use App\Models\Cheque;
use App\Models\Customer;
use App\Models\User;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ChequeFollowUpSummary
{
    public function __construct(private ReceivedChequeRegister $register) {}

    public function sidebar(?User $actor): ?array
    {
        return $this->summaries($actor)['sidebar'] ?? null;
    }

    public function forCustomer(?User $actor, Customer $customer): ?array
    {
        return $this->summaries($actor, $customer)['customer'] ?? null;
    }

    /** A statement and its sidebar share one aggregate, never a cache across requests or users. */
    private function summaries(?User $actor, ?Customer $customer = null): array
    {
        if (!$actor || !PermissionCatalog::userHasPermission($actor, 'cheques.view')
            || !PageAccessCatalog::userCanRoute($actor, 'finance.cheques.index')) {
            return [];
        }

        $key = self::class.'.'.$actor->getKey();
        $scope = request()->attributes;
        if ($scope->has($key) && (!$customer || $scope->get($key)['id'] === $customer->id)) {
            return $scope->get($key);
        }

        $result = ['id' => $customer?->id];
        if (Cheque::tracksCollection() && Schema::hasTable('cheque_tracking_start')
            && DB::table('cheques')->where('id', '>', ChequeTrackingStart::lastChequeId())->exists()) {
            $result += $this->aggregate($customer?->id);
        }
        $scope->set($key, $result);

        return $result;
    }

    private function aggregate(?int $customerId): array
    {
        $today = today('Asia/Tehran');
        $rows = $this->register->current()->where('conflict', 0)->select('bank_state', 'amount')
            ->selectRaw('case when customer_id = ? then 1 else 0 end as own_customer', [$customerId])
            ->selectRaw("case when bank_state in ('in_hand','deposited') then case
                when due_on < ? then 'past' when due_on = ? then 'today' when due_on = ? then 'tomorrow'
                end end as due_bucket", [$today->toDateString(), $today->toDateString(), $today->addDay()->toDateString()])
            ->selectRaw("case when bank_state <> 'bounced' and unallocated > 0 then unallocated else 0 end as remainder")
            // Only split the small set of actionable receipts belonging to the displayed customer.
            ->selectRaw("case when customer_id = ? and bank_state <> 'bounced' and unallocated > 0
                then id end as pending_cheque_id", [$customerId]);
        $groups = DB::query()->fromSub($rows, 'cheque_reminders')
            ->where(fn ($q) => $q->whereNotNull('due_bucket')->orWhere('remainder', '>', 0)->orWhere('own_customer', 1))
            ->groupBy('own_customer', 'bank_state', 'due_bucket', 'pending_cheque_id')
            ->select('own_customer', 'bank_state', 'due_bucket', 'pending_cheque_id')
            ->selectRaw('count(*) as qty, sum(amount) as total, sum(remainder) as free_total,
                sum(case when remainder > 0 then 1 else 0 end) as free_count')->get();

        $empty = ['count' => 0, 'amount' => 0];
        $reminders = array_fill_keys(['past', 'today', 'tomorrow', 'unallocated'], $empty);
        $customer = array_fill_keys(['in_hand', 'deposited', 'bounced', 'unallocated'], $empty);
        $pendingIds = [];
        $count = 0;
        foreach ($groups as $row) {
            // A cheque due today can also be partly unallocated. Count the instrument only once.
            $count += (int) ($row->due_bucket ? $row->qty : $row->free_count);
            if ($row->due_bucket) {
                $reminders[$row->due_bucket]['count'] += (int) $row->qty;
                $reminders[$row->due_bucket]['amount'] += (int) $row->total;
            }
            $reminders['unallocated']['count'] += (int) $row->free_count;
            $reminders['unallocated']['amount'] += (int) $row->free_total;
            if ($row->own_customer) {
                if ($row->pending_cheque_id !== null) {
                    $pendingIds[] = (int) $row->pending_cheque_id;
                }
                if (isset($customer[$row->bank_state])) {
                    $customer[$row->bank_state]['count'] += (int) $row->qty;
                    $customer[$row->bank_state]['amount'] += (int) $row->total;
                }
                $customer['unallocated']['count'] += (int) $row->free_count;
                $customer['unallocated']['amount'] += (int) $row->free_total;
            }
        }

        return [
            'sidebar' => $count ? ['count' => $count, 'groups' => $reminders] : null,
            'customer' => array_sum(array_column($customer, 'count'))
                ? ['groups' => $customer, 'pending_cheque_ids' => $pendingIds] : null,
        ];
    }
}
