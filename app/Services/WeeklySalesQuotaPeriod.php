<?php

namespace App\Services;

use App\Exceptions\WeeklyQuotaSnapshotConflict;
use App\Models\PreinvoiceOrder;
use App\Models\WarehouseSalesLimitRule;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\PageAccessCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Immutable weekly stock bases; the existing SalesLimitUsage remains the consumption source. */
final class WeeklySalesQuotaPeriod
{
    public const LEVEL = 'all_variants';
    public const NORMAL_BPS = 3000;
    // The existing absolute_* fields describe the sales manager's approval ceiling.
    public const ABSOLUTE_BPS = 5000;
    public const LOW_STOCK_THRESHOLD = 5;
    public const TIMEZONE = 'Asia/Tehran';
    private const PERIODS = 'warehouse_sales_limit_periods';
    private const ITEMS = 'warehouse_sales_limit_period_items';

    public static function isWeekly(array $settings): bool
    {
        return ($settings['level'] ?? null) === self::LEVEL;
    }

    public static function available(): bool
    {
        return Schema::hasTable(self::PERIODS) && Schema::hasTable(self::ITEMS);
    }

    /** Use free central stock plus this order's existing holds, before its requested quantity. */
    public static function lowStockExempt(int $available): bool
    {
        return $available > 0 && $available < self::LOW_STOCK_THRESHOLD;
    }

    /** The only weekly cap calculation, used by the guard and review UI. */
    public static function evaluate(int $base, int $used, int $quantity, int $available): array
    {
        if (min($base, $used, $available) < 0 || $quantity <= 0) {
            throw new \InvalidArgumentException('Invalid weekly quota quantities.');
        }
        $exempt = self::lowStockExempt($available);
        $normal = $exempt ? $available : self::cap($base);
        $absolute = $exempt ? $available : self::cap($base, true);
        $projected = $used + $quantity;
        $remaining = $exempt ? $available : max(0, $normal - $used);
        $absoluteRemaining = $exempt ? $available : max(0, $absolute - $used);
        return [
            'low_stock_exempt' => $exempt,
            'base_quantity' => $base, 'used' => $used, 'requested' => $quantity,
            'available_stock' => $available, 'normal_cap' => $normal, 'absolute_cap' => $absolute,
            'normal_remaining' => $remaining, 'absolute_remaining' => $absoluteRemaining,
            'normal_available' => min($remaining, $available), 'absolute_available' => min($absoluteRemaining, $available),
            'projected_usage' => $projected, 'excess' => max(0, $quantity - $remaining),
            'result' => match (true) {
                $quantity > $available => 'stock',
                $exempt => 'normal',
                $projected > $absolute => 'absolute_limit',
                $projected > $normal => 'approval_required',
                default => 'normal',
            },
        ];
    }

    public static function cap(int $base, bool $absolute = false): int
    {
        return intdiv($base * ($absolute ? self::ABSOLUTE_BPS : self::NORMAL_BPS), 10000);
    }

    public static function weekStart(CarbonImmutable $instant): CarbonImmutable
    {
        return $instant->setTimezone(self::TIMEZONE)->startOfWeek(6)->startOfDay();
    }

    private static function clock(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE);
    }

    /** Database datetime values use the application's existing configured timezone. */
    private static function dbTime(CarbonImmutable $time): string
    {
        return $time->setTimezone(config('app.timezone'))->toDateTimeString();
    }

    public static function activationStart(array $settings): string
    {
        $now = self::clock();
        return self::dbTime(($settings['start_mode'] ?? 'next_week') === 'now' ? $now : self::weekStart($now)->addWeek());
    }

    public static function hasStarted(array $settings): bool
    {
        return !empty($settings['weekly_starts_at']) && self::dbTime(self::clock()) >= $settings['weekly_starts_at'];
    }

    public function prepareActive(): void
    {
        if (!self::available() || !Schema::hasColumn('warehouse_sales_limit_rules', 'enabled_at')) return;
        if (!WarehouseSalesLimitRule::query()->whereNotNull('enabled_at')->whereNull('archived_at')->where('settings->level', self::LEVEL)->exists()) return;
        DB::transaction(function () {
            $rules = WarehouseSalesLimitRule::query()->whereNotNull('enabled_at')->whereNull('archived_at')->orderBy('id')->lockForUpdate()->get();
            $service = app(WarehouseSalesLimits::class);
            foreach ($rules as $rule) {
                if (self::isWeekly($rule->settings)) $this->prepare($rule, $service);
            }
        }, 3);
    }

    /** A stopped rule may be resumed with explicit recovery if it missed the new week. */
    public function recoverableWeek(WarehouseSalesLimitRule $rule, ?object $period): ?string
    {
        if ($rule->archived_at || !self::isWeekly($rule->settings) || !self::hasStarted($rule->settings)) return null;
        if ($period && $period->status !== 'failed') return null;
        $now = self::clock();
        $week = self::weekStart($now);
        if (!$period && (!$now->greaterThan(self::periodStart($rule, $week)->addMinutes(5)) || !self::available())) {
            return null;
        }
        return $week->toDateString();
    }

    private static function periodStart(WarehouseSalesLimitRule $rule, CarbonImmutable $week): CarbonImmutable
    {
        $start = CarbonImmutable::parse($rule->settings['weekly_starts_at'], config('app.timezone'))->setTimezone(self::TIMEZONE);
        return $start->greaterThan($week) ? $start : $week;
    }

    /**
     * Recover a missed weekly snapshot from stock that exists now.
     *
     * This deliberately starts a shortened period at the recovery instant; it never
     * pretends that the current stock was the stock at the missed Saturday boundary.
     * The caller must supply an authorized actor and an explicit audit reason.
     */
    public function recover(WarehouseSalesLimitRule $rule, int $actorId, int $expectedVersion, string $reason,
        ?string $expectedWeek = null): object
    {
        if (app()->environment('production') && (config('sales-quota.allow_production_activation') !== true || $expectedWeek === null)) {
            throw ValidationException::withMessages(['recovery' => 'مجوز فعال‌سازی در تولید و تأیید هفتهٔ جاری برای بازیابی الزامی است.']);
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages([
                'reason' => 'دلیل بازیابی باید بین ۱۰ تا ۱۰۰۰ نویسه باشد.',
            ]);
        }

        if (!self::available()) {
            throw ValidationException::withMessages([
                'recovery' => 'ساختار دوره‌های سهمیه هفتگی آماده نیست.',
            ]);
        }

        return DB::transaction(function () use ($rule, $actorId, $expectedVersion, $reason, $expectedWeek): object {
            $actor = User::query()->whereKey($actorId)->lockForUpdate()->first();
            if (!$actor || !$actor->is_active || !$actor->can_access_erp
                || !PageAccessCatalog::userCanRoute($actor, 'warehouse.sales-limits.activation')) {
                throw ValidationException::withMessages(['recovery' => 'حساب انجام‌دهنده مجوز معتبر مدیریت سهمیه فروش را ندارد.']);
            }

            $lockedRule = WarehouseSalesLimitRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
            if ((int) $lockedRule->version !== $expectedVersion) {
                throw ValidationException::withMessages(['recovery' => 'نسخه قانون تغییر کرده است؛ فهرست قوانین را تازه‌سازی و دوباره بررسی کنید.']);
            }
            if (!$lockedRule->enabled_at || $lockedRule->archived_at || !self::isWeekly($lockedRule->settings)) {
                throw ValidationException::withMessages([
                    'recovery' => 'بازیابی فقط برای قانون هفتگی فعال و بایگانی‌نشده مجاز است.',
                ]);
            }
            if (!self::hasStarted($lockedRule->settings)) {
                throw ValidationException::withMessages([
                    'recovery' => 'زمان شروع قانون هفتگی هنوز نرسیده است.',
                ]);
            }

            $activeWeeklyRules = WarehouseSalesLimitRule::query()
                ->whereNotNull('enabled_at')->whereNull('archived_at')
                ->where('settings->level', self::LEVEL)->count();
            if ($activeWeeklyRules !== 1) {
                throw ValidationException::withMessages([
                    'recovery' => 'برای بازیابی باید دقیقاً یک قانون عمومی هفتگی فعال باشد؛ ابتدا تعارض قوانین را برطرف کنید.',
                ]);
            }

            $now = self::clock();
            $week = self::weekStart($now);
            $end = $week->addWeek();
            $startsAt = self::dbTime($now);
            $endsAt = self::dbTime($end);
            if ($now->greaterThanOrEqualTo($end)) {
                throw ValidationException::withMessages([
                    'recovery' => 'بازه هفته جاری برای بازیابی معتبر نیست.',
                ]);
            }

            $existing = DB::table(self::PERIODS)
                ->where('rule_id', $lockedRule->id)
                ->where('week_start', $week->toDateString())
                ->lockForUpdate()->first();

            if ($expectedWeek !== null && ($expectedWeek !== $week->toDateString()
                || $expectedWeek !== $this->recoverableWeek($lockedRule, $existing))) {
                throw ValidationException::withMessages(['recovery' => 'هفته تغییر کرده یا مبنای این هفته قابل بازیابی نیست. فهرست را تازه‌سازی کنید.']);
            }
            if ($existing && $existing->status === 'ready') {
                throw ValidationException::withMessages([
                    'recovery' => 'مبنای معتبر این هفته از قبل ثبت شده است؛ بازیابی مجدد مجاز نیست.',
                ]);
            }
            if ($existing && $existing->status !== 'failed') {
                throw ValidationException::withMessages([
                    'recovery' => 'دوره این هفته در وضعیت دیگری در حال پردازش است؛ ابتدا وضعیت آن بررسی شود.',
                ]);
            }
            if ($existing && DB::table(self::ITEMS)->where('period_id', $existing->id)->exists()) {
                throw ValidationException::withMessages([
                    'recovery' => 'برای دوره ناموفق، اقلام مبنا ثبت شده‌اند؛ بازیابی خودکار برای جلوگیری از بازنویسی سابقه متوقف شد.',
                ]);
            }

            $current = DB::table(self::PERIODS)->where('rule_id', $lockedRule->id)
                ->where('starts_at', '<=', $startsAt)->where('ends_at', '>', $startsAt)
                ->lockForUpdate()->first();
            if ($current && (!$existing || (int) $current->id !== (int) $existing->id)) {
                throw ValidationException::withMessages([
                    'recovery' => 'برای این لحظه دوره دیگری وجود دارد؛ از ایجاد دوره هم‌پوشان جلوگیری شد.',
                ]);
            }

            $previousStatus = $existing->status ?? null;
            $previousReason = $existing->capture_reason ?? null;
            if ($existing) {
                $periodId = (int) $existing->id;
                DB::table(self::PERIODS)->where('id', $periodId)->update([
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'rule_version_at_capture' => $lockedRule->version,
                    'status' => 'building',
                    'captured_at' => null,
                    'capture_reason' => 'manual_recovery',
                    'updated_at' => now(),
                ]);
            } else {
                $periodId = DB::table(self::PERIODS)->insertGetId([
                    'rule_id' => $lockedRule->id,
                    'week_start' => $week->toDateString(),
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'rule_version_at_capture' => $lockedRule->version,
                    'status' => 'building',
                    'captured_at' => null,
                    'capture_reason' => 'manual_recovery',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // weeklyRows performs one catalogue/central-stock read. captured_at records
            // this actual recovery snapshot, not the missed historical boundary.
            $capturedAt = self::clock();
            $snapshot = app(WarehouseSalesLimits::class)->weeklyRows();
            if (!$snapshot['warehouse_id'] || !$snapshot['rows']) {
                throw ValidationException::withMessages([
                    'recovery' => 'انبار مرکزی فعال و یکتا یا تنوع قابل فروش برای ثبت مبنا پیدا نشد.',
                ]);
            }

            if (self::clock()->greaterThanOrEqualTo($end)) {
                throw ValidationException::withMessages(['recovery' => 'هفته در زمان بازیابی تغییر کرد. فهرست را تازه‌سازی کنید.']);
            }
            $this->storeSnapshot($periodId, $snapshot['rows'], $capturedAt, 'manual_recovery');

            DB::table(self::PERIODS)->where('id', $periodId)->update([
                'status' => 'ready',
                'captured_at' => self::dbTime($capturedAt),
                'capture_reason' => 'manual_recovery',
                'updated_at' => now(),
            ]);

            ActivityLogger::logForActor($actorId, 'sales_limit_weekly_manual_recovery', $lockedRule,
                'بازیابی دستی مبنای سهمیه هفتگی با موجودی زمان بازیابی', [
                    'period_id' => $periodId,
                    'week_start' => $week->toDateString(),
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'captured_at' => self::dbTime($capturedAt),
                    'capture_reason' => 'manual_recovery',
                    'recovery_reason' => $reason,
                    'previous_status' => $previousStatus,
                    'previous_capture_reason' => $previousReason,
                    'warehouse_id' => (int) $snapshot['warehouse_id'],
                    'variant_count' => count($snapshot['rows']),
                    'base_stock_total' => array_sum(array_column($snapshot['rows'], 'stock')),
                ]);

            return DB::table(self::PERIODS)->where('id', $periodId)->first();
        }, 3);
    }

    /** Call under the same ordered rule lock used by SalesLimitGuard. */
    public function prepare(WarehouseSalesLimitRule $rule, WarehouseSalesLimits $rules): ?object
    {
        if (!self::isWeekly($rule->settings) || !$rule->enabled_at || $rule->archived_at || !self::hasStarted($rule->settings)) {
            return null;
        }
        if (!self::available()) {
            throw ValidationException::withMessages(['preinvoice' => 'ساختار مبنای سهمیه هفتگی آماده نیست.']);
        }
        $now = self::clock();
        $week = self::weekStart($now);
        $start = self::periodStart($rule, $week);
        $existing = DB::table(self::PERIODS)->where('rule_id', $rule->id)->where('week_start', $week->toDateString())->lockForUpdate()->first();
        if ($existing) return $existing;

        $late = $now->greaterThan($start->addMinutes(5));
        $id = DB::table(self::PERIODS)->insertGetId([
            'rule_id' => $rule->id, 'week_start' => $week->toDateString(),
            'starts_at' => self::dbTime($start), 'ends_at' => self::dbTime($week->addWeek()),
            'rule_version_at_capture' => $rule->version, 'status' => $late ? 'failed' : 'building',
            'capture_reason' => $late ? 'missed_capture_window' : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (!$late) {
            // Read all eligible catalogue rows and their free central stock in ONE SQL statement.
            $captured = self::clock();
            $snapshot = $rules->weeklyRows();
            if ($captured->greaterThan($start->addMinutes(5)) || !$snapshot['warehouse_id']) {
                DB::table(self::PERIODS)->where('id', $id)->update(['status' => 'failed', 'capture_reason' => 'capture_unavailable', 'updated_at' => now()]);
            } else {
                $this->storeSnapshot($id, $snapshot['rows'], $captured,
                    $start->equalTo($week) ? 'week_start' : 'initial_activation');
                DB::table(self::PERIODS)->where('id', $id)->update(['status' => 'ready', 'captured_at' => self::dbTime($captured), 'capture_reason' => $start->equalTo($week) ? 'scheduled' : 'immediate_activation', 'updated_at' => now()]);
            }
        }
        $period = DB::table(self::PERIODS)->where('id', $id)->first();
        ActivityLogger::logForActor(null, 'sales_limit_weekly_'.$period->status, $rule, 'ثبت مبنای سهمیه هفتگی', ['period_id' => $id, 'captured_at' => $period->captured_at, 'reason' => $period->capture_reason]);
        return $period;
    }

    private function storeSnapshot(int $periodId, array $rows, CarbonImmutable $capturedAt, string $source): void
    {
        $at = self::dbTime($capturedAt);
        $recordedAt = now()->toDateTimeString();
        foreach (array_chunk($rows, 500) as $chunk) {
            // An entry observer in this transaction can record a positive quantity
            // before its batch is inserted. On conflict leave that first basis intact.
            DB::table(self::ITEMS)->upsert(array_map(fn ($row) => [
                'period_id' => $periodId,
                'product_id' => $row['product_id'],
                'variant_id' => $row['variant_id'],
                'base_quantity' => $row['stock'],
                'captured_at' => $at,
                'capture_source' => $source,
                'created_at' => $recordedAt,
                'updated_at' => $recordedAt,
            ], $chunk), ['period_id', 'variant_id'], ['variant_id']);
        }
    }

    public function current(WarehouseSalesLimitRule $rule, bool $lock = false, ?string $submittedAt = null): ?object
    {
        if (!self::available()) return null;
        $now = $submittedAt ?? self::dbTime(self::clock());
        $query = DB::table(self::PERIODS)->where('rule_id', $rule->id)->where('starts_at', '<=', $now)->where('ends_at', '>', $now);
        if ($lock) $query->lockForUpdate();
        return $query->first();
    }

    /** Stock/eligibility hooks must run inside the mutation transaction. */
    public function captureVariants(array $ids, string $source, ?int $warehouseId = null): void
    {
        if (!$ids || !self::available()) return;
        if (DB::transactionLevel() === 0) {
            DB::transaction(fn () => $this->captureVariants($ids, $source, $warehouseId), 3);
            return;
        }
        $ruleIds = $this->activeEntryRuleIds();
        if (!$ruleIds) return;
        $catalogue = app(WarehouseSalesLimits::class);
        $snapshot = $catalogue->weeklyRows($ids);
        if (!$snapshot['warehouse_id'] || !$snapshot['rows']
            || ($warehouseId !== null && $warehouseId !== $snapshot['warehouse_id'])) return;
        $periods = $this->entryPeriods($ruleIds, $source);
        if ($periods->isEmpty()) return;
        if ($warehouseId === null) {
            // A sales activation holds product locks, but no stock locks. Read and
            // lock the current central quantities before freezing the first basis.
            $snapshot = $catalogue->withCurrentStock([
                'mode' => 'percent', 'allocation' => 'each', 'minimum' => 0, 'percent_bps' => self::NORMAL_BPS,
            ], $snapshot, true);
        }
        $this->recordEntry($snapshot['rows'], $source, $periods);
    }

    private function activeEntryRuleIds(): array
    {
        // Stock is locked here. Do not take a rule lock in the reverse order.
        if (!Schema::hasColumn('warehouse_sales_limit_rules', 'enabled_at')) return [];

        // Pausing stops enforcement, but resuming reuses the same ready period.
        // Keep its first-entry hooks alive without building a period for a disabled rule.
        $now = self::dbTime(self::clock());
        $open = DB::table(self::PERIODS)->select('rule_id')->where('status', 'ready')
            ->where('starts_at', '<=', $now)->where('ends_at', '>', $now);
        return WarehouseSalesLimitRule::query()->whereNull('archived_at')->where('settings->level', self::LEVEL)
            ->where(fn ($rule) => $rule->whereNotNull('enabled_at')->orWhereIn('id', $open))
            ->get(['id', 'settings'])
            ->filter(fn ($rule) => self::hasStarted($rule->settings))->modelKeys();
    }

    /**
     * A normal read can miss a concurrent Saturday capture under REPEATABLE READ.
     * Only on a miss, use a current read that waits for the builder's commit.
     * Capture and recovery write the period before reading stock. The builder
     * itself may see its own uncommitted row while processing a nested mutation.
     */
    private function entryPeriods(array $ruleIds, string $source): \Illuminate\Support\Collection
    {
        $now = self::dbTime(self::clock());
        $query = DB::table(self::PERIODS)->whereIntegerInRaw('rule_id', $ruleIds)
            ->where('starts_at', '<=', $now)->where('ends_at', '>', $now)->orderBy('id');
        $ready = (clone $query)->where('status', 'ready')->get();
        // A paused rule's ready period must not mask a concurrent capture for the active rule.
        $missing = array_diff($ruleIds, $ready->pluck('rule_id')->all());
        if (!$missing) return $ready;

        try {
            return $ready->concat($query->whereIntegerInRaw('rule_id', $missing)
                ->whereIn('status', ['ready', 'building'])->sharedLock()->get());
        } catch (QueryException $error) {
            // MariaDB 1020 at this specific locking read means the builder committed
            // after the stock writer's snapshot. Other errors retain their normal handling.
            if ($source !== 'first_stock' || DB::transactionLevel() !== 1
                || (int) ($error->errorInfo[1] ?? 0) !== 1020) {
                throw $error;
            }
            throw new WeeklyQuotaSnapshotConflict($error->getMessage(), 1020, $error);
        }
    }

    /** Record a proven first positive entry in the stock/eligibility mutation transaction. */
    public function captureEntry(array $rows, string $source): void
    {
        if (!$rows || !self::available()) return;
        $ruleIds = $this->activeEntryRuleIds();
        if ($ruleIds) $this->recordEntry($rows, $source, $this->entryPeriods($ruleIds, $source));
    }

    private function recordEntry(array $rows, string $source, iterable $periods): void
    {
        $now = self::dbTime(self::clock());
        foreach ($periods as $period) {
            foreach ($rows as $row) {
                if ($row['stock'] <= 0) continue;
                $keys = ['period_id' => $period->id, 'variant_id' => $row['variant_id']];
                $data = ['product_id' => $row['product_id'], 'base_quantity' => $row['stock'], 'captured_at' => $now, 'capture_source' => $source, 'updated_at' => now()];
                $inserted = DB::table(self::ITEMS)->insertOrIgnore($keys + $data + ['created_at' => now()]);
                if (!$inserted) {
                    $inserted = DB::table(self::ITEMS)->where($keys)->where('product_id', $row['product_id'])->where('base_quantity', 0)->update($data);
                }
                if ($inserted && ($rule = WarehouseSalesLimitRule::find($period->rule_id))) {
                    ActivityLogger::log('sales_limit_weekly_entry', $rule, 'ثبت اولین مبنای مثبت تنوع', ['period_id' => $period->id, 'variant_id' => $row['variant_id'], 'base_quantity' => $row['stock'], 'source' => $source]);
                }
            }
        }
    }

    /** Review-stage restriction: an existing official document cannot bypass the submission guard by adding stock. */
    public function assertOfficialIncreaseAllowed(int $variantId, ?int $warehouseId, bool $external, ?PreinvoiceOrder $order = null, bool $lock = true): void
    {
        if (!$variantId || $external || !self::available() || !Schema::hasColumn('warehouse_sales_limit_rules', 'enabled_at')) return;
        $rule = WarehouseSalesLimitRule::query()->whereNotNull('enabled_at')->whereNull('archived_at')
            ->where('settings->level', self::LEVEL)->get(['id', 'settings'])
            ->first(fn ($rule) => self::hasStarted($rule->settings));
        if (!$rule) return;
        $limits = app(WarehouseSalesLimits::class);
        $catalogue = $limits->weeklyRows([$variantId]);
        if (!$catalogue['rows'] || ($warehouseId && $catalogue['warehouse_id'] && $warehouseId !== $catalogue['warehouse_id'])) return;
        if ($order && $catalogue['warehouse_id']) {
            $row = $limits->withCurrentStock($rule->settings, $catalogue, $lock)['rows'][0];
            $held = SalesLimitGuard::officialHolds($order, $lock, $catalogue['warehouse_id']);
            if (self::lowStockExempt($row['stock'] + ($held[$row['key']] ?? 0))) return;
        }
        throw ValidationException::withMessages(['items' => 'افزایش تعداد در سند رسمی مشمول سهمیه هفتگی از این مسیر مجاز نیست؛ برای تعداد بیشتر باید پیش‌فاکتور جدید از مسیر کنترل‌شده سهمیه ثبت شود.']);
    }

    /** Use the stored period and the existing document-based usage service, never a rolling stock cap. */
    public function assess(WarehouseSalesLimitRule $rule, array $rows, array $quantities, int $customerId, int $orderId, SalesLimitUsage $usage, bool $lock = true, ?string $submittedAt = null): array
    {
        $period = $this->current($rule, $lock, $submittedAt);
        if (!$period || $period->status !== 'ready') {
            throw ValidationException::withMessages(['preinvoice' => 'مبنای سهمیه هفته هنوز آماده نیست.']);
        }
        $basesQuery = DB::table(self::ITEMS)->where('period_id', $period->id)->whereIntegerInRaw('variant_id', array_column($rows, 'variant_id'))->orderBy('variant_id');
        if ($lock) $basesQuery->lockForUpdate();
        $bases = $basesQuery->get()->keyBy('variant_id');
        foreach ($rows as &$row) {
            $basis = $bases->get($row['variant_id']);
            if (!$basis || (int) $basis->product_id !== $row['product_id'] || ((int) $basis->base_quantity === 0 && ($row['free_stock'] ?? $row['stock']) > 0)) {
                throw ValidationException::withMessages(['preinvoice' => 'مبنای معتبر سهمیه این تنوع ثبت نشده است: '.$row['product'].' · '.$row['variant']]);
            }
            $row['base_quantity'] = (int) $basis->base_quantity;
            $row['limit'] = self::lowStockExempt($row['stock']) ? $row['stock'] : self::cap($row['base_quantity']);
        }
        unset($row);
        $settings = array_replace($rule->settings, ['period_starts_at' => $period->starts_at, 'period_ends_at' => $period->ends_at]);
        $spent = $usage->calculate($settings, ['rows' => $rows, 'limit' => array_sum(array_column($rows, 'limit'))], $customerId, $orderId, null, $lock);
        return array_map(fn ($row) => $row + self::evaluate($row['base_quantity'], $spent['by_key'][$row['key']]['spent'], $quantities[$row['key']], $row['stock']), $rows);
    }
}
