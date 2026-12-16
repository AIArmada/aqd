<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Enums;

enum MovementStatus: string
{
    case Proposed = 'proposed';
    case Confirmed = 'confirmed';
    case Voided = 'voided';
}
