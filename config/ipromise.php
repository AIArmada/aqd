<?php

declare(strict_types=1);

return [
    'defaults' => [
        'country' => env('IPROMISE_DEFAULT_COUNTRY', 'MY'),
        'currency' => env('IPROMISE_DEFAULT_CURRENCY', 'MYR'),
        'timezone' => env('IPROMISE_DEFAULT_TIMEZONE', 'Asia/Kuala_Lumpur'),
    ],
];
