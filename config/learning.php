<?php

return [
    // Shared labels for the fixed top-level ERP sections. The sidebar renders
    // these same values; Learning only references them and never mutates menus.
    'sidebar_sections' => [
        'products' => 'کالاهای آریا',
        'warehouse' => env('WAREHOUSE_SECTION_NAME', 'انبارداری شرکت آریا'),
        'sales' => 'بازرگانی و فروش',
        'finance' => 'مالی',
        'personnel' => 'پرسنل و همکاری',
        'config' => 'پیکربندی',
    ],
    'disk' => env('LEARNING_DISK', 'learning'),
    'playback_url_hours' => (int) env('LEARNING_PLAYBACK_URL_HOURS', 8),
    'max_video_size_mb' => (int) env('LEARNING_MAX_VIDEO_SIZE_MB', 20480),
    'multipart_part_size_mb' => (int) env('LEARNING_MULTIPART_PART_SIZE_MB', 32), // legacy sessions
    'multipart_relay_part_size_mb' => (int) env('LEARNING_MULTIPART_RELAY_PART_SIZE_MB', 8),
    'multipart_relay_concurrency' => (int) env('LEARNING_MULTIPART_RELAY_CONCURRENCY', 2),
    'multipart_part_url_minutes' => (int) env('LEARNING_MULTIPART_PART_URL_MINUTES', 240),
    'multipart_upload_session_hours' => (int) env('LEARNING_MULTIPART_SESSION_HOURS', 24),
    'multipart_upload_concurrency' => (int) env('LEARNING_MULTIPART_CONCURRENCY', 3),
    'max_attachment_size_kb' => (int) env('LEARNING_MAX_ATTACHMENT_SIZE_KB', 51200),
    'allowed_video_extensions' => ['mp4', 'webm', 'mov', 'm4v'],
    'allowed_attachment_mimes' => [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', '7z',
        'png', 'jpg', 'jpeg', 'webp', 'txt', 'csv',
    ],
];
