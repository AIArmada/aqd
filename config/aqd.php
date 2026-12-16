<?php

declare(strict_types=1);

return [
    'av' => [
        'enabled' => env('AQD_AV_ENABLED', false),
        'host' => env('AQD_CLAMAV_HOST', '127.0.0.1'),
        'port' => env('AQD_CLAMAV_PORT', 3310),
        'timeout_ms' => env('AQD_AV_TIMEOUT_MS', 10000),
        'max_bytes' => env('AQD_AV_MAX_BYTES', 26214400),
    ],
    'billing' => [
        'webhook_secret' => env('AQD_BILLING_WEBHOOK_SECRET'),
    ],
    'defaults' => [
        'country' => env('AQD_DEFAULT_COUNTRY', 'MY'),
        'currency' => env('AQD_DEFAULT_CURRENCY', 'MYR'),
        'timezone' => env('AQD_DEFAULT_TIMEZONE', 'Asia/Kuala_Lumpur'),
    ],
];
