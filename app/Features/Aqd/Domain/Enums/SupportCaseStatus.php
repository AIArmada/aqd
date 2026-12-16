<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Enums;

enum SupportCaseStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
