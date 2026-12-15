<?php

declare(strict_types=1);

return [
    'av' => [
        'enabled' => env('IPROMISE_AV_ENABLED', false),
        'required' => env('IPROMISE_AV_REQUIRED', false),
        'host' => env('IPROMISE_CLAMAV_HOST', '127.0.0.1'),
        'port' => env('IPROMISE_CLAMAV_PORT', 3310),
        'timeout_ms' => env('IPROMISE_AV_TIMEOUT_MS', 10000),
        'max_bytes' => env('IPROMISE_AV_MAX_BYTES', 26214400),
    ],
    'billing' => [
        'webhook_secret' => env('IPROMISE_BILLING_WEBHOOK_SECRET'),
    ],
    'defaults' => [
        'country' => env('IPROMISE_DEFAULT_COUNTRY', 'MY'),
        'currency' => env('IPROMISE_DEFAULT_CURRENCY', 'MYR'),
        'timezone' => env('IPROMISE_DEFAULT_TIMEZONE', 'Asia/Kuala_Lumpur'),
    ],
];
