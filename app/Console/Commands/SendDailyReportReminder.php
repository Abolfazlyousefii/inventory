<?php

namespace App\Console\Commands;

use App\Services\Personnel\DailyReportReminders;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class SendDailyReportReminder extends Command
{
    protected $signature = 'reports:send-reminder {--dry-run : Preview INV user IDs without sending or reserving SMS}';

    protected $description = 'Remind employees still missing today’s work report at 21:00 Tehran time';

    public function handle(DailyReportReminders $reminders): int
    {
        $now = now('Asia/Tehran');
        $dryRun = (bool) $this->option('dry-run');
        $pattern = trim((string) config('report-reminders.pattern'));

        if ($pattern === '') {
            $this->info('Daily report SMS is disabled.');

            return self::SUCCESS;
        }
        if (! ctype_digit($pattern) || (int) $pattern <= 0 || (string) (int) $pattern !== ltrim($pattern, '0')) {
            $this->error('Invalid MELIPAYAMAK_DAILY_REPORT_BODY_ID.');

            return self::FAILURE;
        }
        if (! $dryRun && $now->format('H:i') !== '21:00') {
            $this->warn('No SMS sent outside 21:00 Asia/Tehran. Use --dry-run to preview.');

            return self::SUCCESS;
        }

        $driver = config('sms.default');
        $credentials = filled(config('services.melipayamak.token'))
            || (filled(config('services.melipayamak.username')) && filled(config('services.melipayamak.password')));
        if ($driver !== 'melipayamak' || ! $credentials) {
            $this->warn('Melipayamak is not ready. Check INV’s SMS driver and credentials.');
            if (! $dryRun) {
                if ($driver === 'log') {
                    Log::info('Daily report SMS skipped because INV uses the log driver.');

                    return self::SUCCESS;
                }

                return self::FAILURE;
            }
        }

        $result = $reminders->run($now, $pattern, $dryRun);
        $counts = $result['counts'];
        if ($dryRun) {
            $this->info('Dry run for '.$now->toDateString().' (Asia/Tehran). No SMS sent.');
            $this->line('Eligible INV user IDs ('.count($result['preview']).'): '.implode(', ', $result['preview']));
        } else {
            Log::info('Daily report SMS finished.', ['date' => $now->toDateString()] + $counts);
        }
        $this->line(collect($counts)->map(fn ($value, $key) => $key.'='.$value)->implode(' '));

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
