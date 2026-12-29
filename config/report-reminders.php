<?php

// Add INV user IDs here to skip only the daily report SMS.
$excludedInvUserIds = [149, 152];

$ids = static fn (string $list): array => array_values(array_filter(
    array_map('trim', explode(',', $list)),
    static fn (string $id): bool => $id !== '',
));

return [
    // The approved daily report template has one variable: the employee's name.
    // Set an empty value to disable only this reminder.
    'pattern' => env('MELIPAYAMAK_DAILY_REPORT_BODY_ID', '533252'),

    // CRM exemptions refer to imported identities, never to INV primary keys.
    'excluded_crm_ids' => $ids((string) env('DAILY_REPORT_EXCLUDED_CRM_IDS', '17,43,42,1,30,36,26,32')),

    // Keep any additional exclusions configured locally.
    'excluded_user_ids' => array_values(array_unique(array_merge(
        array_map('strval', $excludedInvUserIds),
        $ids((string) env('DAILY_REPORT_EXCLUDED_USER_IDS', '')),
    ))),
];
