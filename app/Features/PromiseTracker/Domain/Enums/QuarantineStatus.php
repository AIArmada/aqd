<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum QuarantineStatus: string
{
    case Pending = 'pending';
    case Cleared = 'cleared';
    case Rejected = 'rejected';
}
