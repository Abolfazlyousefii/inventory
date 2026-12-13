<?php

namespace App\Services\Sms;

use App\Contracts\OtpSender;
use App\Services\Sms\Drivers\LogDriver;
use Illuminate\Support\Facades\Log;

class OtpSmsSender implements OtpSender
{
    public function __construct(private readonly SmsManager $sms) {}

    public function send(string $phone, string $code): void
    {
        // Unlike general SMS previews, authentication codes must never enter logs.
        if ($this->sms->driver() instanceof LogDriver) {
            Log::info('OTP delivery preview suppressed.');
            return;
        }

        $pattern = (string) config('services.melipayamak.body_id', '');
        if ($pattern !== '') {
            $this->sms->sendPattern($phone, $pattern, [$code]);
            return;
        }

        $this->sms->send($phone, "کد ورود شما: {$code}");
    }
}
