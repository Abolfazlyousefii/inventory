<?php

return [
    // Installation-specific senders who may address every eligible colleague in the chart.
    'all_recipient_sender_ids' => array_values(array_filter(array_map(
        static fn (string $id) => filter_var(trim($id), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
        explode(',', (string) env('ERP_CORRESPONDENCE_ALL_RECIPIENT_SENDER_IDS', ''))
    ))),

    // Staff who can exchange letters with managers and supervisors across units.
    // This list only affects recipient selection and validation.
    'management_contact_ids' => [161], // Saghar Asgari

    // Optional directed exceptions for individual sender-recipient pairs.
    'recipient_exceptions' => [],
];
