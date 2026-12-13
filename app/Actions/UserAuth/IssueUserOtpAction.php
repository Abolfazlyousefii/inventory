<?php

namespace App\Actions\UserAuth;

use App\Contracts\OtpSender;
use App\Exceptions\OtpDeliveryFailed;
use App\Models\User;
use App\Models\UserLoginCode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Shared OTP issuance for the ERP login form and the local diagnostic command. */
class IssueUserOtpAction
{
    public function execute(string $phone, OtpSender $sender): bool
    {
        $user = User::query()->activeErpUsers()->where('phone', $phone)->first();
        if ($user === null) {
            return false;
        }

        // Serialize delivery and replacement, including callers with different IPs.
        $lock = Cache::lock('erp-otp-issue:'.hash('sha256', $phone), 90);
        if (! $lock->get()) {
            throw new OtpDeliveryFailed('ERP OTP delivery already in progress.');
        }
        try {
            $code = (string) random_int(100000, 999999);
            // Retain any existing valid code if delivery is rejected.
            try {
                $sender->send($phone, $code);
            } catch (\Throwable) {
                // Provider exceptions can contain API credentials or message bodies.
                throw new OtpDeliveryFailed('ERP OTP delivery failed.');
            }

            DB::transaction(function () use ($user, $phone, $code): void {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                UserLoginCode::query()->where('user_id', $user->id)->whereNull('consumed_at')
                    ->update(['consumed_at' => now()]);
                UserLoginCode::query()->create([
                    'user_id' => $user->id,
                    'phone' => $phone,
                    'code_hash' => Hash::make($code),
                    'expires_at' => now()->addMinutes(max(1, (int) config('jahesh.otp.expires_minutes', 5))),
                ]);
            });
        } finally {
            $lock->release();
        }

        return true;
    }
}
