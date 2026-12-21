<?php

// Only explicit ERP account IDs may open this report. Empty or malformed entries grant nothing.
$ids = env('SELLER_RETURNS_USER_IDS', '');

return [
    'user_ids' => array_values(array_filter(array_map(
        static fn (string $id) => filter_var(trim($id), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
        explode(',', is_string($ids) ? $ids : '')
    ))),
];
