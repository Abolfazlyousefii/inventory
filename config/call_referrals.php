<?php

// No roles are expanded implicitly. Operator IDs also define whose daily call
// reports can be seen by the designated sales manager.
return [
    'manager_id' => (int) env('CALL_REFERRAL_MANAGER_ID', 0),
    'suggestions' => [
        'shipping' => ['label' => 'ارسال', 'id' => (int) env('CALL_REFERRAL_SHIPPING_ID', 0)],
        'warehouse' => ['label' => 'انبار', 'id' => (int) env('CALL_REFERRAL_WAREHOUSE_ID', 0)],
        'finance' => ['label' => 'مالی', 'id' => (int) env('CALL_REFERRAL_FINANCE_ID', 0)],
        'it' => ['label' => 'مشکل نرم‌افزار', 'id' => (int) env('CALL_REFERRAL_IT_ID', 0)],
    ],
    'operator_ids' => array_values(array_unique(array_filter(array_map(
        static fn (string $id) => filter_var(trim($id), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
        explode(',', (string) env('CALL_REFERRAL_OPERATOR_IDS', ''))
    )))),
];
