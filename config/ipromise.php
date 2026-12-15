<?php

declare(strict_types=1);

return [
    'billing' => [
        'webhook_secret' => env('IPROMISE_BILLING_WEBHOOK_SECRET'),
    ],
    'defaults' => [
        'country' => env('IPROMISE_DEFAULT_COUNTRY', 'MY'),
        'currency' => env('IPROMISE_DEFAULT_CURRENCY', 'MYR'),
        'timezone' => env('IPROMISE_DEFAULT_TIMEZONE', 'Asia/Kuala_Lumpur'),
    ],
];
