<?php

namespace App\Services;

use App\Models\PreinvoiceOrder;
use App\Models\PreinvoiceDraftReservation;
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
        private SalesQuotaApprovalService $approvals,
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

    /** Return true only if at least one saved line passed an enforced weekly assessment. */
    public function check(PreinvoiceOrder $order, ?Collection $rules): bool
    {
        if ($rules === null || $order->external_order_id) {
            return false;
        }

        $instant = now();
        $quantities = $ownHolds = null;
        $weeklyAssessed = false;
        foreach ($rules as $rule) {
            if (!$this->rules->enforced($rule, $instant->toDateString())) {
                continue;
            }
            $quantities ??= $this->quantities($order);
            if (WeeklySalesQuotaPeriod::isWeekly($rule->settings)) {
                $weeklyAssessed = $this->checkWeekly($order, $rule, $quantities) || $weeklyAssessed;
                continue;
            }
            // Returned sales orders still own official holds. Temporary holds have already been released.
            $ownHolds ??= $order->sales_stage ? self::officialHolds($order, true) : [];
            $this->checkIndependentRule($order, $rule, $quantities, $instant, true, $ownHolds);
        }

        // Resubmissions receive their new date. Failed reservations roll back this stamp too.
        $order->forceFill(['sales_limit_submitted_at' => $instant])->saveQuietly();

        return $weeklyAssessed;
    }

    /** Only the seller's personal ceiling is overridable. Never change the original issue date. */
    public function checkManagerIncrease(PreinvoiceOrder $order, array $proposed, bool $lock): void
    {
        if ($order->external_order_id || !$order->items->contains(fn ($item) => (int) ($proposed[$item->id] ?? 0) > $item->quantity)) {
            return;
        }
        $rules = $lock ? $this->lockRules() : WarehouseSalesLimitRule::query()
            ->whereNotNull('enabled_at')->whereNull('archived_at')->get();
        if (!$rules || $rules->isEmpty()) return;
        // Match the official reservation guard even in a read-only manager preview.
        if ($rules->contains(fn ($rule) => WeeklySalesQuotaPeriod::isWeekly($rule->settings) && $this->rules->enforced($rule))) {
            foreach ($order->items as $item) {
                if ((int) ($proposed[$item->id] ?? 0) > $item->quantity) {
                    app(WeeklySalesQuotaPeriod::class)->assertOfficialIncreaseAllowed(
                        (int) $item->variant_id, $item->source_warehouse_id, (bool) $order->external_order_id, $order, $lock
                    );
                }
            }
        }
        $rules = $rules->reject(fn ($rule) => $rule->settings['scope'] === 'seller'
            || WeeklySalesQuotaPeriod::isWeekly($rule->settings));
        if ($rules->isEmpty()) return;

        $this->managerLimits($order, $rules, $lock, $proposed);
    }

    /** Maximum allowed per line for the seller, keeping other order lines unchanged. */
    public function lineLimits(PreinvoiceOrder $order): array
    {
        $rules = WarehouseSalesLimitRule::query()->whereNotNull('enabled_at')->whereNull('archived_at')->get();
        if ($order->external_order_id || $rules->isEmpty()) {
            return [];
        }
        $remaining = $this->managerLimits($order, $rules, false);
        $central = DB::table('warehouses')->where('type', 'central')->value('id');
        $limits = [];
        foreach ($order->items as $item) {
            $key = $item->product_id.':'.($item->variant_id ?? 0);
            if (isset($remaining[$key]) && (!$item->source_warehouse_id || (int) $item->source_warehouse_id === (int) $central)) {
                $limits[$item->id] = max(0, $remaining[$key] + $item->quantity);
            }
        }

        return $limits;
    }

    /** Read-only line hints when no quantities are proposed, otherwise validate only increases. */
    private function managerLimits(PreinvoiceOrder $order, Collection $rules, bool $lock, ?array $proposed = null): array
    {
        $now = now();
        $issued = $order->sales_limit_submitted_at ? \Illuminate\Support\Carbon::parse($order->sales_limit_submitted_at) : null;
        $quantities = $this->quantities($order, $proposed);
        $original = $proposed === null ? null : $this->quantities($order);
        $remaining = [];
        $ownHolds = null;

        foreach ($rules as $rule) {
            if (WeeklySalesQuotaPeriod::isWeekly($rule->settings)) {
                // Increases outside the low-stock exemption require a new submission.
                if ($this->rules->enforced($rule) && WeeklySalesQuotaPeriod::available()) {
                    $variants = $order->items->pluck('variant_id')->filter()->unique()->values()->all();
                    if ($variants) {
                        $ownHolds ??= self::officialHolds($order, $lock);
                        foreach ($this->rules->weeklyRows($variants)['rows'] as $row) {
                            $key = $row['key'];
                            if (WeeklySalesQuotaPeriod::lowStockExempt($row['stock'] + ($ownHolds[$key] ?? 0))) continue;
                            if (isset($quantities[$key])) $remaining[$key] = min($remaining[$key] ?? 0, 0);
                        }
                    }
                }
                continue;
            }

            // A reservation spanning midnight still consumes the original day's quota.
            $instants = $issued && !$issued->isSameDay($now) ? [$now, $issued] : [$now];
            foreach ($instants as $instant) {
                if (!$this->rules->enforced($rule, $instant->toDateString())) continue;
                $ownHolds ??= self::officialHolds($order, $lock);
                $slack = $this->checkIndependentRule($order, $rule, $quantities, $instant, $lock, $ownHolds, $original, $proposed === null);
                foreach ($slack as $key => $value) {
                    $remaining[$key] = min($remaining[$key] ?? PHP_INT_MAX, $value);
                }
            }
        }

        return $remaining;
    }

    /** A weekly exception must never be offered as a way around a separate active limit. */
    public function checkIndependentLimits(PreinvoiceOrder $order, iterable $rules, array $quantities, bool $lock): void
    {
        $instant = now();
        $ownHolds = null;
        foreach ($rules as $rule) {
            if (WeeklySalesQuotaPeriod::isWeekly($rule->settings) || !$this->rules->enforced($rule, $instant->toDateString())) continue;
            if ($ownHolds === null) {
                $ownHolds = $this->ownTemporaryHolds($order, $lock);
                if ($order->sales_stage) {
                    foreach (self::officialHolds($order, $lock) as $key => $qty) {
                        $ownHolds[$key] = ($ownHolds[$key] ?? 0) + $qty;
                    }
                }
            }
            $this->checkIndependentRule($order, $rule, $quantities, $instant, $lock, $ownHolds);
        }
    }

    private function checkIndependentRule(PreinvoiceOrder $order, WarehouseSalesLimitRule $rule, array $quantities,
        \Carbon\CarbonInterface $instant, bool $lock, array $ownHolds, ?array $original = null, bool $preview = false): array
    {
        $settings = $rule->settings;
        $snapshot = $rule->snapshot;
        $matched = array_filter($snapshot['rows'], fn ($row) => isset($quantities[$row['key']]));
        if (!$matched) {
            return [];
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
        if ($original !== null) {
            if ($shared) {
                $keys = array_flip(array_column($matched, 'key'));
                if (array_sum(array_intersect_key($quantities, $keys)) <= array_sum(array_intersect_key($original, $keys))) {
                    return [];
                }
            } else {
                $matched = array_filter($matched, fn ($row) => $quantities[$row['key']] > ($original[$row['key']] ?? 0));
                if (!$matched) return [];
            }
        }
        if (!$shared) {
            $snapshot['rows'] = $matched;
        }
        $snapshot = $this->rules->withCurrentStock($settings, $snapshot, $lock, $ownHolds);
        $usage = $this->usage->calculate($settings, $snapshot, $partyId, $order->id, $instant->toDateTimeString(), $lock);
        $requested = array_sum(array_map(fn ($row) => $quantities[$row['key']], $matched));
        if ($preview) {
            $slack = [];
            foreach ($matched as $row) {
                $key = $row['key'];
                $slack[$key] = $shared ? $usage['remaining'] - $requested
                    : $usage['by_key'][$key]['remaining'] - $quantities[$key];
            }
            return $slack;
        }
        if ($shared) {
            $this->validateAmount($settings, $rule->target_name.' (مشترک)', $requested, $snapshot['limit'], $usage);
            return [];
        }
        foreach ($snapshot['rows'] as $row) {
            $name = self::displayItemName($row);
            $this->validateAmount($settings, $name, $quantities[$row['key']], $row['limit'], $usage['by_key'][$row['key']]);
        }
        return [];
    }

    private function checkWeekly(PreinvoiceOrder $order, WarehouseSalesLimitRule $rule, array $quantities): bool
    {
        $assessment = $this->assessWeeklyOrder($order, $rule, false, $quantities);
        $results = $assessment['results'];
        $approvalRequired = false;

        foreach ($results as $result) {
            if ($result['result'] === 'normal') continue;
            if ($result['result'] === 'approval_required'
                || ($result['result'] === 'absolute_limit' && config('sales-quota.executive_user_id'))) {
                $approvalRequired = true;
                continue;
            }
            $name = self::displayItemName($result);
            if ($result['result'] === 'stock') {
                $maximum = (int) ($result['available_stock'] ?? 0);
                $message = 'موجودی آزاد قابل رزرو برای «'.$name.'» کافی نیست. حداکثر تعداد قابل ثبت در حال حاضر '.$maximum.' عدد است؛ لطفاً تعداد را کاهش دهید.';
            } else {
                $maximum = (int) ($result['absolute_available'] ?? $result['absolute_remaining'] ?? 0);
                $message = 'حداکثر تعداد مجاز این هفته برای «'.$name.'» '.$maximum.' عدد است. تعداد انتخاب‌شده '.$result['requested'].' عدد است؛ لطفاً تعداد را به '.$maximum.' یا کمتر کاهش دهید.';
            }
            throw ValidationException::withMessages([
                'preinvoice' => strtr($message, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']),
                'sales_quota' => 'SALES_QUOTA_'.strtoupper($result['result']),
            ]);
        }

        if ($approvalRequired) {
            $access = app(SalesQuotaAccess::class);
            $approver = $access->assignedApprover($rule->settings);
            if (empty($rule->settings['override_enabled']) || !$approver
                || !$access->covers($approver, (int) $order->created_by, (int) $order->seller_id)) {
                throw ValidationException::withMessages([
                    'preinvoice' => 'درخواست افزایش سهمیه برای این سند در دسترس نیست. تعداد را کاهش دهید یا از مسئول فروش بخواهید دسترسی مدیر و چارت تیم را بررسی کند.',
                    'sales_quota' => 'SALES_QUOTA_APPROVAL_DISABLED',
                ]);
            }
        }

        if ($approvalRequired && !$this->approvals->consumeForSubmission($order, $rule, $assessment)) {
            $special = collect($results)->firstWhere('result', 'absolute_limit');
            $first = $special ?: collect($results)->firstWhere('result', 'approval_required');
            $name = self::displayItemName($first);
            $message = 'تعداد انتخاب‌شده از سهمیه عادی هفتگی بیشتر است. برای ادامه، درخواست افزایش سهمیه را ارسال کنید تا مدیر فروش آن را بررسی کند.';
            if ($special) {
                $message = 'برای فروش بیش از ۵۰٪ «'.$name.'» درخواست فروش ویژه را به مدیر فروش بفرستید. تأیید نهایی با مهندس دست‌آموز است.';
            } else $message .= ' '.$name.'؛ مصرف قبلی: '.$first['used'].'، مانده عادی: '.$first['normal_available'].'، حداکثر قابل درخواست با تأیید: '.$first['absolute_available'].'، تعداد انتخاب‌شده: '.$first['requested'];
            throw ValidationException::withMessages([
                'preinvoice' => strtr($message, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']),
                'sales_quota' => 'SALES_QUOTA_APPROVAL_REQUIRED',
            ]);
        }

        return $results !== [];
    }

    /**
     * Shared authoritative weekly assessment for seller requests, manager decisions and final submission.
     * Call inside a transaction after the active quota rules and order have been locked.
     */
    public function assessWeeklyOrder(
        PreinvoiceOrder $order,
        WarehouseSalesLimitRule $rule,
        bool $includeOwnTemporaryHolds = false,
        ?array $quantities = null,
        bool $lock = true
    ): array {
        $quantities ??= $this->quantities($order);
        $variantIds = array_values(array_filter(array_map(fn ($key) => (int) explode(':', $key)[1], array_keys($quantities))));
        if (!$variantIds) return ['results' => [], 'period' => null, 'quantities' => $quantities];

        $catalogue = $this->rules->weeklyRows($variantIds);
        $rows = array_values(array_filter($catalogue['rows'], fn ($row) => isset($quantities[$row['key']])));
        if (!$rows) return ['results' => [], 'period' => null, 'quantities' => $quantities];
        if (!$catalogue['warehouse_id'] || !$order->customer_id) {
            throw ValidationException::withMessages(['preinvoice' => 'انبار مرکزی فعال و مشتری معتبر برای سهمیه هفتگی لازم است.']);
        }

        $period = app(WeeklySalesQuotaPeriod::class)->current($rule, $lock);
        if (!$period || $period->status !== 'ready') {
            throw ValidationException::withMessages(['preinvoice' => 'مبنای سهمیه هفتگی آماده نیست؛ ارسال پیش‌فاکتور تا تشکیل مبنای معتبر متوقف شد.']);
        }

        // The stock projection performs the existing ordered locking read for central stock rows.
        $rows = $this->rules->withCurrentStock($rule->settings, ['rows' => $rows], $lock)['rows'];
        $official = self::officialHolds($order, $lock, $catalogue['warehouse_id']);
        $temporary = $includeOwnTemporaryHolds ? $this->ownTemporaryHolds($order, $lock) : [];

        foreach ($rows as &$row) {
            $free = (int) $row['stock'];
            $ownTemporary = $temporary[$row['key']] ?? 0;
            $row['free_stock'] = $free + $ownTemporary;
            $row['stock'] = $free
                + ($official[$row['key']] ?? 0)
                + $ownTemporary;
        }
        unset($row);

        $results = app(WeeklySalesQuotaPeriod::class)->assess(
            $rule, $rows, $quantities, (int) $order->customer_id, (int) $order->id, $this->usage, $lock
        );

        return ['results' => $results, 'period' => $period, 'quantities' => $quantities, 'warehouse_id' => $catalogue['warehouse_id']];
    }

    private function ownTemporaryHolds(PreinvoiceOrder $order, bool $lock): array
    {
        $central = DB::table('warehouses')->where('type', 'central')->value('id');
        $temporaryQuery = PreinvoiceDraftReservation::query()
            ->where('user_id', $order->created_by)
            ->where(function ($query) use ($order) {
                $query->where('preinvoice_order_id', $order->id);
                if ($order->draft_token) $query->orWhere('token', $order->draft_token);
            })
            ->where(fn ($source) => $source->whereNull('source_warehouse_id')
                ->orWhere('source_warehouse_id', 0)->orWhere('source_warehouse_id', $central))
            ->whereIn('reservation_scope', [PreinvoiceDraftReservation::SCOPE_TEMPORARY_ONLINE, PreinvoiceDraftReservation::SCOPE_TEMPORARY_IN_PERSON])
            ->whereNull('released_at')->whereNull('release_reason')->whereNull('converted_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where('quantity', '>', 0)->orderBy('id');
        if ($lock) $temporaryQuery->lockForUpdate();
        return $temporaryQuery->get()->groupBy(fn ($reservation) => $reservation->product_id.':'.$reservation->variant_id)
            ->map(fn ($items) => (int) $items->sum('quantity'))->all();
    }

    public static function officialHolds(PreinvoiceOrder $order, bool $lock, ?int $central = null): array
    {
        $central ??= DB::table('warehouses')->where('type', 'central')->value('id');
        $officialQuery = PreinvoiceDraftReservation::query()->where('preinvoice_order_id', $order->id)
            ->where('reservation_scope', PreinvoiceDraftReservation::SCOPE_OFFICIAL)
            ->whereNull('released_at')->whereNull('release_reason')->whereNull('converted_at')
            ->where(fn ($q) => $q->whereNull('source_warehouse_id')->orWhere('source_warehouse_id', 0)->orWhere('source_warehouse_id', $central))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where('quantity', '>', 0)->orderBy('id');
        if ($lock) $officialQuery->lockForUpdate();
        return $officialQuery->get()->groupBy(fn ($reservation) => $reservation->product_id.':'.($reservation->variant_id ?? 0))
            ->map(fn ($items) => (int) $items->sum('quantity'))->all();
    }

    private function quantities(PreinvoiceOrder $order, ?array $proposed = null): array
    {
        $central = DB::table('warehouses')->where('type', 'central')->value('id');
        $quantities = [];
        foreach ($order->items()->get(['id', 'product_id', 'variant_id', 'quantity', 'source_warehouse_id']) as $line) {
            if ($line->source_warehouse_id && (int) $line->source_warehouse_id !== (int) $central) {
                continue;
            }
            $key = $line->product_id.':'.($line->variant_id ?? 0);
            $quantities[$key] = ($quantities[$key] ?? 0) + (int) ($proposed[$line->id] ?? $line->quantity);
        }

        return $quantities;
    }

    public static function displayItemName(array $row): string
    {
        $product = trim((string) ($row['product'] ?? ''));
        $variant = trim((string) ($row['variant'] ?? ''));

        if ($product !== '' && $variant !== '' && str_starts_with($variant, $product)) {
            $suffix = substr($variant, strlen($product));
            if ($suffix === '' || preg_match('/^[\s·–—-]/u', $suffix)) {
                $variant = trim((string) preg_replace('/^[\s·–—-]+/u', '', $suffix));
            }
        }

        if ($product !== '' && $variant !== '' && $variant !== 'بدون تنوع') {
            return $product.' · '.$variant;
        }

        return $product !== '' ? $product : $variant;
    }

    private function validateAmount(array $settings, string $name, int $requested, int $limit, array $usage): void
    {
        $remaining = (int) $usage['remaining'];
        $minimum = (int) $settings['minimum'];
        if ($requested >= $minimum && $requested <= $remaining) {
            return;
        }

        $scope = match ($settings['scope']) {
            'seller' => 'فروشنده',
            'customer' => 'مشتری',
            'company' => 'کل مجموعه',
            'document' => 'این پیش‌فاکتور',
        };
        $period = match ($settings['period'] ?? null) {
            'day' => 'روزانه',
            'range' => 'در بازه تعیین‌شده',
            default => '',
        };

        $faNumber = static fn ($value): string => strtr((string) $value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);

        if ($requested < $minimum) {
            $minimumText = $faNumber($minimum);
            $reason = "حداقل سفارش {$minimumText} عدد است. برای ادامه، تعداد را به حداقل {$minimumText} عدد برسانید.";
        } else {
            $limitText = $faNumber($limit);
            $spentText = $faNumber($usage['spent']);
            $remainingText = $faNumber($remaining);
            $reason = "از سقف {$limitText} عدد، {$spentText} عدد مصرف شده و {$remainingText} عدد باقی مانده است. ";
            $reason .= "برای ادامه، تعداد این تنوع را حداکثر به {$remainingText} عدد کاهش دهید. ";
            $reason .= "اگر مشتری به تعداد بیشتری نیاز دارد، از مدیر فروش بخواهید محدودیت سهمیه روزانه را بررسی و در صورت صلاحدید اصلاح کند. ";
            $reason .= "توجه: تأیید استثنای سهمیه هفتگی، این محدودیت جداگانه را تغییر نمی‌دهد.";
        }

        $periodLabel = $period !== '' ? $period.' ' : '';
        $requestedText = $faNumber($requested);
        $message = "سهمیه {$periodLabel}{$scope} برای «{$name}» رعایت نشده است. تعداد درخواستی {$requestedText} عدد است. {$reason}";
        $errors = ['preinvoice' => $message];
        if ($requested >= $minimum && $period !== '') {
            $errors['sales_limit'] = 'SALES_LIMIT_DAILY_OR_RANGE';
        }

        throw ValidationException::withMessages($errors);
    }
}
