<?php

namespace App\Services;

use App\Models\PreinvoiceOrder;
use App\Models\WarehouseSalesLimitRule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Run inside the same transaction that issues the official stock reservation. */
final class SalesLimitGuard
{
    public function __construct(
        private WarehouseSalesLimits $rules,
        private SalesLimitUsage $usage,
    ) {}

    /** Acquire in a consistent order before writing order lines or releasing stock. */
    public function lockRules(): ?Collection
    {
        if (!Schema::hasColumn('warehouse_sales_limit_rules', 'enabled_at')
            || !Schema::hasColumn('preinvoice_orders', 'sales_limit_submitted_at')) {
            return null;
        }

        return WarehouseSalesLimitRule::query()->whereNotNull('enabled_at')
            ->whereNull('archived_at')->orderBy('id')->lockForUpdate()->get();
    }

    public function check(PreinvoiceOrder $order, ?Collection $rules): void
    {
        if ($rules === null || $order->external_order_id) {
            return;
        }

        $instant = now();
        $quantities = null;
        foreach ($rules as $rule) {
            if (!$this->rules->enforced($rule, $instant->toDateString())) {
                continue;
            }
            $quantities ??= $this->quantities($order);
            $settings = $rule->settings;
            $snapshot = $rule->snapshot;
            $matched = array_filter($snapshot['rows'], fn ($row) => isset($quantities[$row['key']]));
            if (!$matched) {
                continue;
            }

            $partyId = match ($settings['scope']) {
                'customer' => $order->customer_id,
                'seller' => $order->seller_id ?: $order->created_by,
                default => null,
            };
            if (!$partyId && in_array($settings['scope'], ['customer', 'seller'], true)) {
                $who = $settings['scope'] === 'customer' ? 'مشتری' : 'فروشنده';
                throw ValidationException::withMessages(['preinvoice' => "برای بررسی سهمیه، {$who} پیش‌فاکتور باید مشخص باشد."]);
            }

            $shared = $settings['allocation'] === 'shared';
            if (!$shared) {
                $snapshot['rows'] = $matched;
            }
            // The order's own temporary hold has already been released. The stored
            // snapshot fixes the selected keys, never the number allowed today.
            $snapshot = $this->rules->withCurrentStock($settings, $snapshot, true);
            $usage = $this->usage->calculate($settings, $snapshot, $partyId, $order->id, $instant->toDateTimeString(), true);
            if ($shared) {
                $requested = array_sum(array_map(fn ($row) => $quantities[$row['key']], $matched));
                $this->validateAmount($settings, $rule->target_name.' (مشترک)', $requested, $snapshot['limit'], $usage);
                continue;
            }
            foreach ($snapshot['rows'] as $row) {
                $name = $row['product'].($row['variant_id'] ? ' · '.$row['variant'] : '');
                $this->validateAmount($settings, $name, $quantities[$row['key']], $row['limit'], $usage['by_key'][$row['key']]);
            }
        }

        // Resubmissions receive their new date. Failed reservations roll back this stamp too.
        $order->forceFill(['sales_limit_submitted_at' => $instant])->saveQuietly();
    }

    private function quantities(PreinvoiceOrder $order): array
    {
        $central = DB::table('warehouses')->where('type', 'central')->value('id');
        $quantities = [];
        foreach ($order->items()->get(['product_id', 'variant_id', 'quantity', 'source_warehouse_id']) as $line) {
            if ($line->source_warehouse_id && (int) $line->source_warehouse_id !== (int) $central) {
                continue;
            }
            $key = $line->product_id.':'.($line->variant_id ?? 0);
            $quantities[$key] = ($quantities[$key] ?? 0) + (int) $line->quantity;
        }

        return $quantities;
    }

    private function validateAmount(array $settings, string $name, int $requested, int $limit, array $usage): void
    {
        $remaining = $usage['remaining'];
        $minimum = $settings['minimum'];
        if ($requested >= $minimum && $requested <= $remaining) {
            return;
        }
        $scope = match ($settings['scope']) {
            'seller' => 'فروشنده',
            'customer' => 'مشتری',
            'company' => 'کل مجموعه',
            'document' => 'این پیش‌فاکتور',
        };
        $period = $settings['scope'] === 'document' ? '' : ($settings['period'] === 'range' ? ' در کل بازه' : ' امروز');
        $reason = $requested < $minimum ? "حداقل سفارش {$minimum} عدد است." : "از سقف {$limit} عدد، {$usage['spent']} عدد مصرف شده و {$remaining} عدد باقی مانده است.";
        $message = "سهمیهٔ {$scope}{$period} برای «{$name}» رعایت نشده است. تعداد درخواستی {$requested} عدد است. {$reason}";
        throw ValidationException::withMessages([
            'preinvoice' => strtr($message, ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹']),
        ]);
    }
}
