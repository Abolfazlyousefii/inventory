<?php

return [
    'otp' => [
        'driver' => env('OTP_SMS_DRIVER', 'log'),
        'expires_minutes' => (int) env('CUSTOMER_OTP_EXPIRES_MINUTES', 5),
        'password_setup_minutes' => (int) env('USER_OTP_PASSWORD_SETUP_MINUTES', 10),
        'user_cooldown_seconds' => (int) env('USER_OTP_COOLDOWN_SECONDS', 60),
        'cooldown_seconds' => (int) env('CUSTOMER_OTP_COOLDOWN_SECONDS', 60),
    ],
];
