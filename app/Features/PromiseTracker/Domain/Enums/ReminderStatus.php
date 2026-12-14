<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum ReminderStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Dismissed = 'dismissed';
    case Snoozed = 'snoozed';
}
