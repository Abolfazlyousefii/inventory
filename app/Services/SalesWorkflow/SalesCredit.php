<?php

namespace App\Services\SalesWorkflow;

use App\Models\CustomerLedger;
use App\Models\PreinvoiceOrder;
use App\Services\ChequeCollectionProjection;
use App\Services\ChequeTrackingStart;
use App\Support\OpenAccountAccess;
use App\Support\SalesWorkflow;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class SalesCredit
{
    /** A permission without a policy is an existing, unpriced open-account agreement. */
    public function policy(?int $customerId, bool $lock = false): ?array
    {
        if (!$customerId || !SalesWorkflow::enabled() || !Schema::hasTable('sales_credit_policies')) {
            return null;
        }
        $get = static fn ($query) => $lock ? $query->lockForUpdate()->first() : $query->first();
        $row = $get(DB::table('sales_credit_policies')->where('customer_id', $customerId));
        if (!$row) {
            return null;
        }
        $group = $row->group_id ? $get(DB::table('sales_credit_groups')->where('id', $row->group_id)) : null;
        $permission = $get(DB::table('sales_open_account_permissions')->where('customer_id', $customerId)->latest('id'));
        if ($permission && !$permission->allowed) {
            return null;
        }
        $source = $group ?? $row;
        if (($row->group_id && !$group) || (int) $source->limit_rial < 1
            || $row->months > 60 || $row->rate < 0 || $row->rate > 100 || ($row->rate > 0 && !$row->months)
            || !in_array($row->fee_mode, ['simple', 'compound'], true)) {
            throw ValidationException::withMessages(['credit' => 'شرایط اعتبار مشتری معتبر نیست. تنظیمات اعتبار را بررسی کنید.']);
        }

        $policy = [
            'customer_id' => $customerId, 'group_id' => $row->group_id ? (int) $row->group_id : null,
            'group' => $group?->name, 'limit' => (int) $source->limit_rial,
            'include_pending_cheques' => (bool) $source->include_pending_cheques,
            'months' => (int) $row->months, 'rate' => (float) $row->rate, 'fee_mode' => $row->fee_mode,
        ];
        $policy['fingerprint'] = self::digest([$policy, $row->id, $row->revision, $group?->revision, $permission?->id]);

        return $policy;
    }

    private static function digest(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** Round once, to whole rials. A later receipt never re-prices this obligation. */
    public static function fee(int $principal, array $policy): int
    {
        $monthly = BigDecimal::of((string) $policy['rate'])->dividedBy(100, 6);
        $factor = $policy['fee_mode'] === 'simple'
            ? $monthly->multipliedBy($policy['months'])
            : $monthly->plus(1)->power($policy['months'])->minus(1);
        $fee = $factor->multipliedBy($principal)->toScale(0, RoundingMode::HalfUp);
        if ($fee->isGreaterThan(999_999_999_999_999)) {
            throw ValidationException::withMessages(['credit' => 'کارمزد از محدودهٔ مبلغ مجاز بیشتر است.']);
        }

        return $fee->toInt();
    }

    private function relevant(?array $policy, array $plan): bool
    {
        return $policy && (!empty($plan['open_amount'])
            || ($policy['include_pending_cheques'] && !empty($plan['cheques'])));
    }

    public function price(int $customerId, array &$plan, mixed $seen, bool $lock): ?array
    {
        if (empty($plan['open_amount']) && empty($plan['cheques'])) {
            return null;
        }
        $policy = $this->policy($customerId, $lock);
        if (!$this->relevant($policy, $plan)) {
            return null;
        }
        if ($lock && (!is_string($seen) || !hash_equals($policy['fingerprint'], $seen))) {
            throw ValidationException::withMessages(['credit' => 'شرایط اعتبار تغییر کرده است. صفحه را تازه و مبلغ را دوباره بررسی کنید.']);
        }
        if (isset($plan['open_amount'])) {
            $fee = self::fee($plan['open_amount'], $policy);
            if ($plan['total'] + $fee > 999_999_999_999_999) {
                throw ValidationException::withMessages(['credit' => 'مبلغ نهایی با کارمزد بیشتر از حد مجاز است.']);
            }
            $plan['open_principal'] = $plan['open_amount'];
            $plan['open_fee'] = $fee;
            $plan['open_amount'] += $fee;
            $plan['increase'] += $fee;
            $plan['total'] += $fee;
        }

        return $this->projection($policy, $plan, $lock);
    }

    /** Group members share capacity, but a credit balance never pays another member's debt. */
    public function projection(array $policy, array $plan = [], bool $lock = false, array $receipts = [], bool $financePreview = false, int $cashCredit = 0): array
    {
        $id = $policy['customer_id'];
        $ids = [$id];
        if ($policy['group_id']) {
            $members = DB::table('sales_credit_policies')->where('group_id', $policy['group_id'])->orderBy('customer_id');
            $ids = ($lock ? $members->lockForUpdate() : $members)->pluck('customer_id')->all();
        }
        [$balances, $pending] = $this->balances($ids, $policy['include_pending_cheques'] ? $ids : [], $lock);
        if (!isset($balances[$id])) {
            throw ValidationException::withMessages(['credit' => 'عضویت مشتری تغییر کرده است. صفحه را تازه کنید.']);
        }

        return $this->forecast($policy, $plan, $balances, array_sum($pending), $receipts, $financePreview, $cashCredit);
    }

    /**
     * The directory shows a signed personal ledger balance next to the shared credit position.
     * The page already provides the effective ceiling and cheque option from the group or policy.
     *
     * @return array<int, array{balance:int, available:?int, excess:?int, exposure:int, counted_cheques:int}>
     */
    public function diamondBalances(Collection $customers): array
    {
        if ($customers->isEmpty()) {
            return [];
        }

        $groups = $customers->pluck('group_id')->filter()->unique();
        $members = $groups->isEmpty() ? collect() : DB::table('sales_credit_policies')
            ->whereIn('group_id', $groups)->get(['group_id', 'customer_id'])
            ->groupBy('group_id')->map(fn ($rows) => $rows->pluck('customer_id')->all());

        $scopes = $withCheques = [];
        foreach ($customers as $customer) {
            $ids = $members->get($customer->group_id, [$customer->id]);
            $scopes[$customer->id] = $ids;
            if ($customer->include_pending_cheques) {
                $withCheques = array_merge($withCheques, $ids);
            }
        }
        $ids = array_unique(array_merge(...array_values($scopes)));
        [$balances, $pending] = $this->balances($ids, array_unique($withCheques), false);

        $result = [];
        foreach ($customers as $customer) {
            $id = (int) $customer->id;
            if (!isset($balances[$id]) || !in_array($id, $scopes[$id])) {
                throw ValidationException::withMessages(['credit' => 'عضویت مشتری تغییر کرده است. صفحه را تازه کنید.']);
            }
            $keys = array_flip($scopes[$id]);
            $limit = (int) $customer->limit_rial;
            $usage = $this->forecast([
                'customer_id' => $id, 'limit' => $limit,
                'include_pending_cheques' => (bool) $customer->include_pending_cheques,
            ], [], array_intersect_key($balances, $keys), array_sum(array_intersect_key($pending, $keys)));
            $result[$id] = [
                'balance' => $balances[$id] - ($pending[$id] ?? 0),
                'available' => $limit > 0 ? $usage['available'] : null,
                'excess' => $limit > 0 ? $usage['excess'] : null,
                'exposure' => $usage['exposure'],
                'counted_cheques' => $usage['pending'],
            ];
        }

        return $result;
    }

    /** Load each customer once for the visible page, including other members of shared ceilings. */
    public function financeExcesses(Collection $orders): array
    {
        $candidates = $orders->filter(static function (PreinvoiceOrder $order) {
            $plan = $order->sales_terms['plan'] ?? [];
            return $order->sales_stage === 'finance' && $order->customer_id
                && (!empty($plan['open_amount']) || !empty($plan['cheques']))
                && SalesWorkflow::hasMatchingSchedule($plan, (int) $order->total_price);
        });
        if ($candidates->isEmpty() || !Schema::hasTable('sales_credit_policies')) {
            return [];
        }

        $limits = DB::table('sales_credit_policies as p')
            ->leftJoin('sales_credit_groups as g', 'g.id', '=', 'p.group_id')
            ->whereIn('p.customer_id', $candidates->pluck('customer_id')->unique())
            ->select(['p.customer_id', 'p.group_id'])
            ->selectRaw('COALESCE(g.limit_rial, p.limit_rial) as ceiling, COALESCE(g.include_pending_cheques, p.include_pending_cheques) as count_cheques')
            ->selectSub(DB::table('sales_open_account_permissions')->select('allowed')
                ->whereColumn('customer_id', 'p.customer_id')->latest('id')->limit(1), 'allowed')
            ->get()->filter(fn ($row) => $row->ceiling > 0 && ($row->allowed === null || $row->allowed))
            ->keyBy('customer_id');
        if ($limits->isEmpty()) {
            return [];
        }
        $groups = $limits->pluck('group_id')->filter()->unique();
        $members = $groups->isEmpty() ? collect() : DB::table('sales_credit_policies')
            ->whereIn('group_id', $groups)->get(['group_id', 'customer_id'])->groupBy('group_id');
        $scopes = $withCheques = [];
        foreach ($limits as $id => $row) {
            $scopes[$id] = $row->group_id ? $members->get($row->group_id, collect())->pluck('customer_id')->all() : [$id];
            if ($row->count_cheques) {
                $withCheques = array_merge($withCheques, $scopes[$id]);
            }
        }
        [$balances, $pending] = $this->balances(array_unique(array_merge(...array_values($scopes))), array_unique($withCheques), false);
        $warnings = [];
        foreach ($candidates as $order) {
            $id = $order->customer_id;
            $row = $limits->get($id);
            if (!$row || !isset($balances[$id]) || !in_array($id, $scopes[$id])) {
                continue;
            }
            $plan = $order->sales_terms['plan'];
            $policy = ['customer_id' => $id, 'limit' => (int) $row->ceiling, 'include_pending_cheques' => (bool) $row->count_cheques];
            if (!$this->relevant($policy, $plan)) {
                continue;
            }
            $keys = array_flip($scopes[$id]);
            $usage = $this->forecast($policy, $plan, array_intersect_key($balances, $keys), array_sum(array_intersect_key($pending, $keys)));
            if ($usage['excess'] > 0) {
                $warnings[$order->id] = $usage['excess'];
            }
        }

        return $warnings;
    }

    private function balances(array $ids, array $withCheques, bool $lock): array
    {
        // Current, locking reads at posting avoid stale snapshots after two finance approvals race.
        $customers = DB::table('customers')->whereIn('id', $ids)->orderBy('id');
        $balances = ($lock ? $customers->lockForUpdate() : $customers)->pluck('opening_balance', 'id')->map(fn ($v) => (int) $v)->all();
        $ledger = CustomerLedger::effectiveForBalance()->whereIn('customer_id', $ids)->orderBy('id');
        foreach (($lock ? $ledger->lockForUpdate() : $ledger)->get(['customer_id', 'type', 'amount']) as $row) {
            $balances[$row->customer_id] += match ($row->type) {
                'debit' => (int) $row->amount, 'credit' => -(int) $row->amount, default => 0,
            };
        }
        $pending = [];
        if ($withCheques) {
            $cheques = DB::table('cheques as c')->join('invoice_payments as p', 'p.id', '=', 'c.invoice_payment_id')
                ->whereIn('p.customer_id', $withCheques)->where('c.id', '>', ChequeTrackingStart::lastChequeId())
                ->where('p.method', 'cheque')
                ->where(fn ($q) => $q->whereNull('c.collection_state')->orWhereNotIn('c.collection_state', ['replaced','cash_settled','cleared']))
                ->whereIn(DB::raw('('.ChequeCollectionProjection::stateSql().')'), ['in_hand', 'deposited', 'bounced'])
                ->orderBy('c.id');
            foreach (($lock ? $cheques->lockForUpdate() : $cheques)->get(['p.customer_id', 'c.amount']) as $row) {
                $balances[$row->customer_id] += (int) $row->amount;
                $pending[$row->customer_id] = ($pending[$row->customer_id] ?? 0) + (int) $row->amount;
            }
        }

        return [$balances, $pending];
    }

    private function forecast(array $policy, array $plan, array $balances, int $pending, array $receipts = [], bool $financePreview = false, int $cashCredit = 0): array
    {
        $id = $policy['customer_id'];
        $addition = (int) ($plan['open_amount'] ?? 0) + $cashCredit;
        if ($policy['include_pending_cheques']) {
            $addition += array_sum(array_column($plan['cheques'] ?? [], 'amount'));
        }
        // A pre-existing receipt has already reduced the ledger. Allocating it gives no second credit.
        foreach ($receipts as $receipt) {
            if (isset($receipt['prior']) && !($policy['include_pending_cheques'] && $receipt['method'] === 'cheque')) {
                $addition += $receipt['amount'];
            }
        }
        $exposure = array_sum(array_map(static fn ($n) => max(0, $n), $balances));
        $projected = $exposure - max(0, $balances[$id]) + max(0, $balances[$id] + $addition);
        $available = max(0, $policy['limit'] - $exposure);
        $excess = max(0, $projected - $policy['limit']);

        if ($financePreview) {
            // Only this member's remaining positive credit can absorb a previously booked receipt.
            $policy['prior_offset'] = max(0, -($balances[$id] + $addition));
        }

        return $policy + compact('pending', 'exposure', 'available', 'projected', 'excess');
    }

    /** The ceiling is advisory. Eligibility, signed terms and the fee still have to match. */
    public function issue(PreinvoiceOrder $order, ?array $current): ?string
    {
        $terms = $order->sales_terms;
        $plan = $terms['plan'] ?? [];
        $saved = $terms['credit'] ?? null;
        if (!$saved && !$this->relevant($current, $plan) && !isset($plan['open_fee'])) {
            return null;
        }
        if (!$current || !$saved || $current['fingerprint'] !== ($saved['fingerprint'] ?? null)
            || (!empty($plan['open_amount']) && (!OpenAccountAccess::allowed($order->customer_id, DB::transactionLevel() > 0)
                || ($terms['open_customer_id'] ?? null) !== (int) $order->customer_id))) {
            return 'مجوز یا شرایط اعتبار تغییر کرده است. برای بررسی مجدد به مدیر فروش ارجاع دهید.';
        }
        if (!empty($plan['open_amount']) && (!is_int($plan['open_principal'] ?? null) || $plan['open_principal'] <= 0
            || ($plan['open_fee'] ?? null) !== self::fee($plan['open_principal'], $current)
            || $plan['open_principal'] + $plan['open_fee'] !== $plan['open_amount'])) {
            return 'کارمزد حساب‌باز با توافق مشتری مطابقت ندارد. به مدیر فروش ارجاع دهید.';
        }

        return null;
    }

    public function verifyForPosting(PreinvoiceOrder $order, array $plan, array $receipts, int $cashCredit = 0): void
    {
        if (empty($plan['open_amount']) && empty($plan['cheques']) && !isset($order->sales_terms['credit'])) {
            return;
        }
        $policy = $this->policy($order->customer_id, true);
        $current = $this->relevant($policy, $plan) ? $this->projection($policy, $plan, true, $receipts, cashCredit: $cashCredit) : null;
        if ($message = $this->issue($order, $current)) {
            throw ValidationException::withMessages(['credit' => $message]);
        }
    }
}
