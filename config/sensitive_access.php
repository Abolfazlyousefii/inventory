<?php

// These lists cap existing permissions. Membership never grants a role or page.
$ids = static function (string $key): array {
    $values = array_map('trim', explode(',', (string) env($key, '')));

    return array_values(array_filter(array_map(
        static fn (string $value) => ctype_digit($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false,
        $values
    )));
};

return [
    'enabled' => env('ERP_SENSITIVE_ACCESS_ENABLED', false),
    'staff' => $ids('ERP_STAFF_ADMIN_IDS'),
    'bank' => $ids('ERP_INVOICE_BANK_EDITOR_IDS'),
    'finance' => $ids('ERP_FINANCE_WRITER_IDS'),
];
