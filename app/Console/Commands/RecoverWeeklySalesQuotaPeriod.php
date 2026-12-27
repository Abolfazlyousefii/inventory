<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\WarehouseSalesLimitRule;
use App\Services\WeeklySalesQuotaPeriod;
use App\Support\PageAccessCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecoverWeeklySalesQuotaPeriod extends Command
{
    protected $signature = 'sales-limits:recover-weekly-period
        {rule : شناسه قانون هفتگی}
        {--actor= : شناسه کاربر مجاز انجام‌دهنده بازیابی}
        {--expected-version= : نسخه فعلی قانون برای جلوگیری از بازیابی روی تنظیمات قدیمی}
        {--reason= : دلیل مستند بازیابی}
        {--confirm : تأیید صریح ثبت مبنای جدید از موجودی فعلی}';

    protected $description = 'Recover a missed weekly quota snapshot as an audited shortened local period.';

    public function handle(WeeklySalesQuotaPeriod $periods): int
    {
        if (!app()->environment('local', 'testing')) {
            $this->error('این فرمان بازیابی فقط در محیط local یا testing قابل اجراست.');
            return self::FAILURE;
        }

        if (!$this->option('confirm')) {
            $this->error('برای تأیید آگاهانه بازیابی، گزینه --confirm را اضافه کنید.');
            return self::FAILURE;
        }

        $ruleId = filter_var($this->argument('rule'), FILTER_VALIDATE_INT);
        $actorId = filter_var($this->option('actor'), FILTER_VALIDATE_INT);
        $version = filter_var($this->option('expected-version'), FILTER_VALIDATE_INT);
        $reason = trim((string) $this->option('reason'));

        if (!$ruleId || !$actorId || !$version || mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
            $this->error('شناسه قانون، شناسه انجام‌دهنده، نسخه قانون و دلیل ۱۰ تا ۱۰۰۰ نویسه‌ای الزامی است.');
            return self::FAILURE;
        }

        $actor = User::query()->find($actorId);
        if (!$actor || !$actor->is_active || !$actor->can_access_erp
            || !PageAccessCatalog::userCanRoute($actor, 'warehouse.sales-limits.activation')) {
            $this->error('حساب انجام‌دهنده فعال نیست یا مجوز مدیریت سهمیه فروش را ندارد.');
            return self::FAILURE;
        }

        $rule = WarehouseSalesLimitRule::query()->find($ruleId);
        if (!$rule) {
            $this->error('قانون سهمیه موردنظر پیدا نشد.');
            return self::FAILURE;
        }
        if ((int) $rule->version !== $version) {
            $this->error('نسخه قانون تغییر کرده است؛ فهرست قوانین را تازه‌سازی و دوباره بررسی کنید.');
            return self::FAILURE;
        }

        try {
            $period = $periods->recover($rule, (int) $actor->id, (int) $version, $reason);
        } catch (ValidationException $exception) {
            $this->error(collect($exception->errors())->flatten()->first() ?: 'بازیابی مبنای سهمیه انجام نشد.');
            return self::FAILURE;
        }

        $this->info('مبنای سهمیه با موفقیت و به‌صورت بازیابی مدیریتی ثبت شد.');
        $this->table(
            ['دوره', 'شروع واقعی', 'پایان', 'وضعیت', 'تعداد تنوع'],
            [[
                $period->id,
                $period->starts_at,
                $period->ends_at,
                $period->status,
                DB::table('warehouse_sales_limit_period_items')->where('period_id', $period->id)->count(),
            ]]
        );

        return self::SUCCESS;
    }
}
