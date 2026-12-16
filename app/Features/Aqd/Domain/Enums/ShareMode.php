<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Enums;

enum ShareMode: string
{
    case Percentage = 'percentage';
    case Fixed = 'fixed';
}
