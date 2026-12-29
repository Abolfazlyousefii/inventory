<?php

namespace App\Services;

use App\Models\PreinvoiceDraftReservation as Hold;
use App\Models\PreinvoiceOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseSalesLimitRule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read-only projection for manager polling. The caller has already restricted the
 * batch to this manager's scope. All decisions still perform their own locked checks.
 */
final class SalesQuotaPendingReview
{
    public function __construct(
        private readonly SalesQuotaAccess $access,
        private readonly WeeklySalesQuotaPeriod $periods,
        private readonly WarehouseSalesLimits $limits,
        private readonly SalesLimitUsage $usage,
    ) {}

    /** Load each group of related records once, including across different customers. */
    public function assessments(Collection $requests): iterable
    {
        $rules = WarehouseSalesLimitRule::whereKey($requests->pluck('rule_id')->unique()->all())
            ->whereNotNull('enabled_at')->whereNull('archived_at')->get(['id', 'version', 'settings'])->keyBy('id');
        $requesters = User::whereKey($requests->pluck('requester_id')->unique()->all())
            ->with(['permissions', 'roles.permissions'])->get()->filter(fn ($user) => $this->access->canRequest($user))->keyBy('id');
        $orders = PreinvoiceOrder::whereKey($requests->pluck('preinvoice_order_id')->unique()->all())
            ->whereIn('status', [PreinvoiceOrder::STATUS_DRAFT, PreinvoiceOrder::STATUS_RETURNED_TO_SALES,
                PreinvoiceOrder::STATUS_RESERVATION_EXPIRED, PreinvoiceOrder::STATUS_PENDING_FINANCE])
            ->whereDoesntHave('invoice')
            ->with('items:preinvoice_order_id,product_id,variant_id,source_warehouse_id,quantity')
            ->get(['id', 'uuid', 'status', 'external_order_id', 'created_by', 'seller_id', 'customer_id', 'draft_token',
                'sales_stage', 'stock_released_at', 'stock_frozen_until'])
            ->filter(fn ($order) => SalesQuotaDocument::editableStage($order))->keyBy('id');
        $sources = Warehouse::pluck('type', 'id')->all();

        foreach ($requests->groupBy('rule_id') as $ruleId => $group) {
            $rule = $rules->get($ruleId);
            if (!$rule || !WeeklySalesQuotaPeriod::hasStarted($rule->settings)) continue;
            $period = $this->periods->current($rule);
            if (!$period || $period->status !== 'ready') continue;
            $candidates = $variants = [];
            foreach ($group as $approval) {
                $order = $orders->get($approval->preinvoice_order_id);
                if (!$order || $order->external_order_id || !$order->customer_id || !$requesters->has($approval->requester_id)
                    || (int) $approval->period_id !== (int) $period->id) continue;
                try {
                    $saved = SalesQuotaDocument::canonical($order->items->toArray(), $sources);
                    $proposal = SalesQuotaDocument::proposal($approval, $sources);
                } catch (ValidationException) {
                    continue;
                }
                if ($proposal !== null && !hash_equals((string) $approval->document_version, SalesQuotaDocument::version($order, $saved))) continue;
                $lines = $proposal ?? $saved;
                // A referred order still has its original commitment. Exclude only that order
                // from this customer's usage, exactly as the final locked submission does.
                if (SalesQuotaDocument::isLiveReferral($order)) {
                    try {
                        $assessment = app(SalesLimitGuard::class)->assessWeeklyOrder(
                            $order, $rule, true, SalesQuotaDocument::centralQuantities($lines), false
                        );
                    } catch (ValidationException) {
                        continue;
                    }
                    if ($assessment['results']) yield [$approval, $order, $rule, $assessment, $lines];
                    continue;
                }
                foreach ($lines as $line) {
                    if (!$line['source_warehouse_id'] && $line['variant_id']) $variants[$line['variant_id']] = true;
                }
                $candidates[] = [$approval, $order, $lines];
            }
            if (!$variants) continue;
            $catalogue = $this->limits->weeklyRows(array_keys($variants));
            if (!$catalogue['warehouse_id'] || !$catalogue['rows']) continue;
            $rows = array_column($catalogue['rows'], null, 'key');
            $bases = DB::table('warehouse_sales_limit_period_items')->where('period_id', $period->id)
                ->whereIntegerInRaw('variant_id', array_keys($variants))->get()->keyBy('variant_id');
            $spent = $this->usage->weeklyByCustomer($rows, $orders->pluck('customer_id')->unique()->all(), $period);
            $holds = $this->centralHolds($orders, $catalogue['warehouse_id']);

            foreach ($candidates as [$approval, $order, $lines]) {
                $results = [];
                foreach (SalesQuotaDocument::centralQuantities($lines) as $key => $quantity) {
                    if (!isset($rows[$key])) continue;
                    $row = $rows[$key];
                    $base = $bases->get($row['variant_id']);
                    if (!$base || (int) $base->product_id !== $row['product_id'] || $base->base_quantity <= 0 || $quantity <= 0) continue 2;
                    $available = $row['stock'] + ($holds[$order->id][$key] ?? 0);
                    $results[] = $row + WeeklySalesQuotaPeriod::evaluate(
                        (int) $base->base_quantity, $spent[$order->customer_id][$key] ?? 0, $quantity, $available
                    );
                }
                if ($results) yield [$approval, $order, $rule, compact('period', 'results'), $lines];
            }
        }
    }

    /** Count a temporary hold only once when both its order and draft token match. */
    private function centralHolds(Collection $orders, int $warehouseId): array
    {
        $temporary = [Hold::SCOPE_TEMPORARY_ONLINE, Hold::SCOPE_TEMPORARY_IN_PERSON];
        $byToken = $orders->filter(fn ($order) => $order->draft_token)->groupBy('draft_token');
        $query = Hold::where(fn ($q) => $q->whereIntegerInRaw('preinvoice_order_id', $orders->keys()->all())
            ->orWhereIn('token', $byToken->keys()->all()))
            ->whereIn('reservation_scope', [Hold::SCOPE_OFFICIAL, ...$temporary])
            ->where(fn ($q) => $q->whereNull('source_warehouse_id')->orWhereIn('source_warehouse_id', [0, $warehouseId]))
            ->whereNull('released_at')->whereNull('release_reason')->whereNull('converted_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where('quantity', '>', 0);
        $holds = [];
        foreach ($query->get(['preinvoice_order_id', 'user_id', 'token', 'reservation_scope', 'product_id', 'variant_id', 'quantity']) as $hold) {
            // A temporary hold can belong to a draft token before it has an order ID.
            $targets = $orders->only($hold->preinvoice_order_id === null ? [] : [$hold->preinvoice_order_id]);
            if ($hold->reservation_scope !== Hold::SCOPE_OFFICIAL) {
                $targets = $targets->merge($byToken->get($hold->token, []))->where('created_by', $hold->user_id);
            }
            foreach ($targets as $order) {
                $key = $hold->product_id.':'.$hold->variant_id;
                $holds[$order->id][$key] = ($holds[$order->id][$key] ?? 0) + (int) $hold->quantity;
            }
        }
        return $holds;
    }
}
