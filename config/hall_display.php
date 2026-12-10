<?php

return [
    'access_key' => env('HALL_MANAGEMENT_ACCESS_KEY', env('HALL_DISPLAY_ACCESS_KEY', '')),
    'refresh_seconds' => 15,
    // Company-wide flow metadata on the private management display; full content retains its own policy.
    'correspondence_enabled' => env('HALL_CORRESPONDENCE_ENABLED', false),
    'cookie_hours' => 12,
    'reservation_hours' => 24,
    'warning_minutes' => ['reserved' => 30, 'finance' => 45, 'warehouse' => 60, 'shipping' => 90],
];
