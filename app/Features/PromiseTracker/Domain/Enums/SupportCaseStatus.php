<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum SupportCaseStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
