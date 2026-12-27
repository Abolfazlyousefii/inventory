<?php

namespace App\Support;

use App\Models\PreinvoiceOrder;
use App\Models\User;

final class SalesWorkflow
{
    public static function enabled(): bool
    {
        return app()->environment('local', 'testing', 'production') && config('sales_workflow.enabled') === true;
    }

    public static function canReview(User $user, ?string $stage): bool
    {
        if (! self::enabled() || ! in_array($stage, ['manager', 'finance'], true)
            || $user->is_active === false || $user->can_access_erp === false
            || ($stage === 'finance' && AccountStatementAccess::readOnly($user))) {
            return false;
        }
        return PageAccessCatalog::userCan($user, $stage === 'manager'
            ? 'page.sales.manager_review' : 'page.sales.preinvoice_finance_review');
    }

    public static function localAssignment(User $user, mixed $configuredId): bool
    {
        $id = filter_var($configuredId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return app()->environment('local', 'testing') && self::enabled()
            && $id !== false && $user->getKey() === $id
            && $user->is_active && $user->can_access_erp;
    }

    public static function version(PreinvoiceOrder $order): string
    {
        return hash('sha256', json_encode([
            FinanceDocumentVersion::token($order), $order->sales_stage,
            $order->sales_history, $order->sales_terms, $order->stock_frozen_until?->timestamp,
            $order->items->pluck('source_warehouse_id', 'id'),
        ], JSON_THROW_ON_ERROR));
    }

    /** A malformed agreement can be referred back, but must never become a receipt form. */
    public static function hasMatchingSchedule(mixed $plan, int $total): bool
    {
        if (! is_array($plan) || $total <= 0 || ($plan['total'] ?? null) !== $total
            || ! is_int($plan['cash'] ?? null) || $plan['cash'] < 0
            || ! is_array($plan['cheques'] ?? null) || ! array_is_list($plan['cheques'])
            || (isset($plan['increase']) && ! is_int($plan['increase']))
            || (isset($plan['rate']) && ! is_numeric($plan['rate']))) {
            return false;
        }

        $sum = $plan['cash'];
        $fee = $plan['open_fee'] ?? 0;
        if (!is_int($fee) || $fee < 0 || $fee > ($plan['increase'] ?? 0)
            || (isset($plan['open_fee']) && (!is_int($plan['open_principal'] ?? null)
                || $plan['open_principal'] < 1 || $plan['open_principal'] + $fee !== ($plan['open_amount'] ?? null)))) {
            return false;
        }
        if (array_key_exists('open_account', $plan) || array_key_exists('open_amount', $plan)) {
            if (($plan['open_account'] ?? null) !== true || ! is_int($plan['open_amount'] ?? null)
                || $plan['open_amount'] <= 0 || $plan['open_amount'] > $total
                || ($plan['increase'] ?? 0) < 0
                || (! $plan['cheques'] && (($plan['increase'] ?? 0) !== $fee || (float) ($plan['rate'] ?? 0) !== 0.0))) {
                return false;
            }
            $sum += $plan['open_amount'];
        }
        foreach ($plan['cheques'] as $row) {
            if (! is_array($row) || ! is_int($row['amount'] ?? null) || $row['amount'] < 1
                || ! is_string($row['due_date'] ?? null) || ! JalaliDate::toGregorianDate($row['due_date'])) {
                return false;
            }
            $sum += $row['amount'];
        }

        return $sum === $total;
    }

    /** Display the exact agreement. Never reprice a cheque after sales approval. */
    public static function paymentSummary(array $plan): array
    {
        $net = (int) ($plan['net'] ?? 0);

        return [
            'cheque_total' => array_sum(array_column($plan['cheques'] ?? [], 'amount')),
            'increase_percent' => $net > 0 ? round(100 * ($plan['increase'] ?? 0) / $net, 2) : 0,
        ];
    }

    public static function record(PreinvoiceOrder $order, User $actor, string $action, string $note, string $changes = ''): void
    {
        $at = now('Asia/Tehran');
        $order->sales_history = [...($order->sales_history ?? []), [
            'user_id' => $actor->getKey(), 'actor' => $actor->name,
            'at' => JalaliDate::dateTime($at), 'time' => $at->toIso8601String(),
            'action' => $action, 'note' => trim($note), 'changes' => $changes,
        ]];
    }
}
