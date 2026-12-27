<?php

$managers = env('SALES_OPEN_ACCOUNT_MANAGER_IDS', '');
$managerIds = explode(',', is_string($managers) ? $managers : '');
$queueIds = static fn (string $key): array => array_values(array_filter(array_map(
    static fn (string $id) => filter_var(trim($id), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
    explode(',', (string) env($key, ''))
)));
if (env('APP_ENV') === 'local') {
    $localManager = env('SALES_LOCAL_CREDIT_USER_ID');
    if (is_string($localManager)) {
        $managerIds[] = $localManager;
    }
}

return [
    'enabled' => env('SALES_WORKFLOW_ENABLED', false),
    'separate_queues' => env('SALES_SEPARATE_QUEUES', false),
    'queue_supervisors' => $queueIds('SALES_QUEUE_SUPERVISOR_IDS'),
    'queue_assignments' => [
        'page.sales.manager_review' => $queueIds('SALES_QUEUE_MANAGER_IDS'),
        'page.sales.preinvoice_finance_review' => $queueIds('SALES_QUEUE_FINANCE_IDS'),
        'page.warehouse.collection' => $queueIds('SALES_QUEUE_COLLECTION_IDS'),
        'page.warehouse.shipping' => $queueIds('SALES_QUEUE_SHIPPING_IDS'),
    ],
    // Keep an existing backlog out of automatic deletion during a rollout.
    'preserve_drafts_through_id' => (int) env('PREINVOICE_PRESERVE_DRAFTS_THROUGH_ID', 0),
    // Local review assignments must never change a shared role or be imported into production.
    'local_review_user_id' => env('APP_ENV') === 'local' ? env('SALES_LOCAL_REVIEW_USER_ID') : null,
    'local_discount_user_id' => env('APP_ENV') === 'local' ? env('SALES_LOCAL_DISCOUNT_USER_ID') : null,
    'open_account_manager_ids' => array_values(array_filter(array_map(
        static fn (string $id) => filter_var(trim($id), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
        $managerIds
    ))),
    'legal_text' => env('SALES_WORKFLOW_LEGAL_TEXT', 'چک‌های موضوع این فاکتور در شهر گرگان معامله شده‌اند.'),
];
