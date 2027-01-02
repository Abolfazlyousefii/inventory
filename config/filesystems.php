<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root'   => storage_path('app/private'),
            'serve'  => true,
            'throw'  => false,
            'report' => false,
        ],

        'public' => [
            'driver'     => 'local',
            'root'       => storage_path('app/public'),
            'url'        => rtrim(env('APP_URL', 'http://localhost'), '/') . '/storage',
            'visibility' => 'public',
            'throw'      => false,
            'report'     => false,
        ],

        'arvan' => [
            'driver'                  => 's3',
            'key'                     => env('AWS_ACCESS_KEY_ID'),
            'secret'                  => env('AWS_SECRET_ACCESS_KEY'),
            'region'                  => env('AWS_DEFAULT_REGION'),
            'bucket'                  => env('AWS_BUCKET'),
            'url'                     => env('AWS_URL'),
            'endpoint'                => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw'                   => false,
            'visibility'              => 'public',
        ],

        'profile_photos' => [
            'driver' => 'local',
            'root' => env('PROFILE_PHOTOS_ROOT', storage_path('app/private/profile-photos')),
            'visibility' => 'private',
            'throw' => true,
        ],

        // Never use the public product bucket or the default local disk for chat.
        // Private Arvan S3 prefix reserved for internal training media.
        // A dedicated LEARNING_S3_BUCKET can be configured later without changing application code.
        'learning' => [
            'driver' => 's3',
            'key' => env('LEARNING_S3_KEY', env('MESSENGER_S3_KEY')),
            'secret' => env('LEARNING_S3_SECRET', env('MESSENGER_S3_SECRET')),
            'region' => env('LEARNING_S3_REGION', env('MESSENGER_S3_REGION')),
            'bucket' => env('LEARNING_S3_BUCKET', env('MESSENGER_S3_BUCKET')),
            'endpoint' => env('LEARNING_S3_ENDPOINT', env('MESSENGER_S3_ENDPOINT')),
            'use_path_style_endpoint' => env('LEARNING_S3_PATH_STYLE', env('MESSENGER_S3_PATH_STYLE', true)),
            'root' => 'academy',
            'visibility' => 'private',
            'throw' => true,
        ],

        'messenger_s3' => [
            'driver' => 's3',
            // Bound connection failures during private uploads and best-effort cleanup.
            'http' => ['connect_timeout' => 3, 'timeout' => 25],
            'retries' => 0,
            'key' => env('MESSENGER_S3_KEY', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('MESSENGER_S3_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('MESSENGER_S3_REGION', env('AWS_DEFAULT_REGION')),
            'bucket' => env('MESSENGER_S3_BUCKET'),
            'endpoint' => env('MESSENGER_S3_ENDPOINT', env('AWS_ENDPOINT')),
            'use_path_style_endpoint' => env('MESSENGER_S3_PATH_STYLE', true),
            'visibility' => 'private',
            'throw' => true,
        ],


    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
