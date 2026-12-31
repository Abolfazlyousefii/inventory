<?php

// Test fixtures opt in explicitly, independently of any local ERP account.
$testing = env('APP_ENV') === 'testing';

return [
    // Explicit identity, independent of administrator privileges and the manager permission.
    'executive_user_id' => $testing ? null : env('SALES_QUOTA_EXECUTIVE_USER_ID', 152),
    // Permission to activate a rule, never an instruction to switch an existing rule on or off.
    'allow_production_activation' => !$testing && env('SALES_QUOTA_ALLOW_PRODUCTION_ACTIVATION', false) === true,
    // Both unset keeps team scope. A partial or mismatched pair disables approvals.
    'all_sellers_approver_id' => $testing ? null : env('SALES_QUOTA_ALL_SELLERS_APPROVER_ID'),
    'all_sellers_approver_phone' => $testing ? null : env('SALES_QUOTA_ALL_SELLERS_APPROVER_PHONE'),
    // A second reviewer shares only the pinned manager's queue, with a separate direct grant and OTP.
    'delegate_id' => $testing ? null : env('SALES_QUOTA_DELEGATE_ID'),
    'delegate_phone' => $testing ? null : env('SALES_QUOTA_DELEGATE_PHONE'),
    // Explicit, first-stage only. A matching direct permission is also required for each account.
    'system_reviewer_ids' => $testing ? [] : array_values(array_unique(array_map('intval', array_filter(
        array_map('trim', explode(',', (string) env('SALES_QUOTA_SYSTEM_REVIEWER_IDS', ''))),
        static fn (string $id) => preg_match('/^[1-9][0-9]*$/D', $id) && (string) (int) $id === $id
    )))),
    'request_pattern' => env('SALES_QUOTA_REQUEST_SMS_PATTERN'),
    'otp_pattern' => env('SALES_QUOTA_OTP_SMS_PATTERN'),
    'result_pattern' => env('SALES_QUOTA_RESULT_SMS_PATTERN'),
    'request_ttl_hours' => 24,
    'approval_ttl_minutes' => 30,
    'otp_ttl_minutes' => 5,
    'otp_max_attempts' => 5,
    'otp_max_sends' => 3,
    'otp_resend_seconds' => 60,
    'otp_manager_hourly_limit' => max(1, (int) env('SALES_QUOTA_OTP_MANAGER_HOURLY_LIMIT', 10)),
    'otp_requester_hourly_limit' => max(1, (int) env('SALES_QUOTA_OTP_REQUESTER_HOURLY_LIMIT', 10)),
    'outbox_batch_size' => 50,
    'outbox_lock_seconds' => 120,
    'outbox_max_attempts' => 8,
    'outbox_retry_base_seconds' => 30,
];
