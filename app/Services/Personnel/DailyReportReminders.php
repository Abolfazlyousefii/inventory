<?php

namespace App\Services\Personnel;

use App\Exceptions\SmsDeliveryException;
use App\Models\User;
use App\Services\Sms\SmsManager;
use App\Support\PhoneNormalizer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class DailyReportReminders
{
    public function __construct(
        private readonly MissingWorkReports $reports,
        private readonly SmsManager $sms,
    ) {}

    public function run(Carbon $day, string $pattern, bool $dryRun): array
    {
        // SMS eligibility depends on the employee's access, independent of the review chain.
        $people = User::with(['permissions', 'roles.permissions'])->orderBy('id')->get([
            'id', 'name', 'phone', 'crm_user_id', 'external_crm_id',
            'is_active', 'can_access_erp', 'show_in_organization_chart',
        ]);

        $excludedUsers = array_flip(config('report-reminders.excluded_user_ids', []));
        $excludedCrm = array_flip(config('report-reminders.excluded_crm_ids', []));
        $team = $people->filter(function (User $user) use ($excludedUsers, $excludedCrm): bool {
            $crmId = filled($user->crm_user_id) ? $user->crm_user_id : $user->external_crm_id;

            return ! isset($excludedUsers[$user->id]) && ! isset($excludedCrm[(string) $crmId])
                && $this->reports->isReporter($user);
        });

        $missing = $this->reports->forDay($team, $day)['missing'];
        $counts = ['accepted' => 0, 'failed' => 0, 'invalid_phone' => 0, 'duplicate' => 0, 'resolved' => 0];
        $preview = [];
        $seen = [];
        $date = $day->toDateString();
        $expires = $day->copy()->startOfDay()->addDay();

        foreach ($missing as $user) {
            $phone = PhoneNormalizer::normalize((string) $user->phone);
            if (! preg_match('/^09[0-9]{9}$/D', $phone)) {
                $counts['invalid_phone']++;

                continue;
            }

            // A previous HTTP call may have taken several seconds. Recheck before dispatch.
            if (! $dryRun && $seen && $this->reports->forDay(collect([$user]), $day)['missing']->isEmpty()) {
                $counts['resolved']++;

                continue;
            }

            $key = 'daily-report-sms:'.$date.':'.hash_hmac('sha256', $phone, (string) config('app.key'));
            // Reserve before sending. A timeout may happen after the provider accepted the SMS.
            if (isset($seen[$key]) || ($dryRun ? Cache::has($key) : ! Cache::add($key, true, $expires))) {
                $counts['duplicate']++;

                continue;
            }
            $seen[$key] = true;
            if ($dryRun) {
                $preview[] = (int) $user->id;

                continue;
            }

            // The legacy Melipayamak endpoint separates variables with semicolons.
            $name = Str::squish(str_replace(';', ' ', (string) $user->name));
            try {
                $this->sms->sendPattern($phone, $pattern, [$name !== '' ? $name : 'همکار گرامی']);
                $counts['accepted']++;
            } catch (Throwable $e) {
                $counts['failed']++;
                Log::warning('Daily report SMS was not confirmed.', [
                    'date' => $date, 'user_id' => $user->id,
                    'reason' => $e instanceof SmsDeliveryException ? $e->reason : $e::class,
                ]);
            }
        }

        return ['counts' => $counts, 'preview' => $preview];
    }
}
