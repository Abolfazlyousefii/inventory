<?php

return [
    // Account IDs are local to each installation. Ordinary inactive accounts remain manageable.
    'archived_user_ids' => array_values(array_unique(array_map('intval', array_filter(
        array_map('trim', explode(',', (string) env('ERP_ARCHIVED_USER_IDS', ''))),
        static fn (string $id): bool => ctype_digit($id) && (int) $id > 0,
    )))),
];
