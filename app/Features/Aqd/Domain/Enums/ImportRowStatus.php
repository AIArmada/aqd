<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Enums;

enum ImportRowStatus: string
{
    case Pending = 'pending';
    case Matched = 'matched';
    case Dismissed = 'dismissed';
}
