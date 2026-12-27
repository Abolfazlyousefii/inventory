<?php

namespace App\Services;

use App\Exceptions\SalesQuotaOtpConfigurationException;
use App\Models\User;
use App\Services\Sms\Drivers\LogDriver;
use App\Services\Sms\Drivers\MelipayamakDriver;
use App\Services\Sms\SmsManager;
use InvalidArgumentException;
use RuntimeException;

final class SalesQuotaOtpMessenger
{
    public function __construct(private readonly SmsManager $sms, private readonly SalesQuotaAccess $access) {}

    /** Local checks only. Run before issuing a challenge or consuming a send. */
    public function assertConfigured(): void
    {
        try {
            $driver = $this->sms->driver();
        } catch (InvalidArgumentException) {
            throw new SalesQuotaOtpConfigurationException('سرویس پیامک شناخته نشد. از پشتیبانی بخواهید تنظیمات پیامک را بررسی کند.');
        }

        // Never pass a usable code to the log driver.
        if ($driver instanceof LogDriver) {
            throw new SalesQuotaOtpConfigurationException('ارسال پیامک در این محیط غیرفعال است. برای فعال‌سازی با پشتیبانی تماس بگیرید.');
        }

        $pattern = trim((string) config('sales-quota.otp_pattern', ''));
        if (!ctype_digit($pattern) || (int) $pattern <= 0 || (string) (int) $pattern !== ltrim($pattern, '0')) {
            throw new SalesQuotaOtpConfigurationException('الگوی تأیید سهمیه تنظیم نشده یا شناسه آن معتبر نیست. از پشتیبانی بخواهید شناسه الگوی تأییدشده ملی‌پیامک را ثبت کند.');
        }
        foreach (['services.melipayamak.body_id', 'sales-approval.sms_pattern', 'sales-quota.request_pattern',
            'sales-quota.result_pattern'] as $key) {
            if (ltrim(trim((string) config($key)), '0') === ltrim($pattern, '0')) {
                throw new SalesQuotaOtpConfigurationException('برای تأیید سهمیه باید الگوی جداگانه‌ای ثبت شود. لطفاً با پشتیبانی تماس بگیرید.');
            }
        }

        if ($driver instanceof MelipayamakDriver && blank(config('services.melipayamak.token'))
            && (blank(config('services.melipayamak.username')) || blank(config('services.melipayamak.password')))) {
            throw new SalesQuotaOtpConfigurationException('اتصال به ملی‌پیامک تنظیم نشده است. لطفاً با پشتیبانی تماس بگیرید.');
        }
    }

    public function send(User $manager, string $preinvoiceNumber, string $code): void
    {
        $phone = $this->access->approverPhone($manager);
        if (!$phone) throw new RuntimeException('شماره همراه مدیر فروش معتبر نیست.');

        $this->assertConfigured();
        $pattern = trim((string) config('sales-quota.otp_pattern', ''));
        // The driver throws on failure. Keep the document number as a string to preserve leading zeroes.
        $this->sms->sendPattern($phone, $pattern, [$preinvoiceNumber, $code]);
    }
}
