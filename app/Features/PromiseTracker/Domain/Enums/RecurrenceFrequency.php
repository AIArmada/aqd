<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum RecurrenceFrequency: string
{
    case Weekly = 'weekly';
    case Monthly = 'monthly';
}
