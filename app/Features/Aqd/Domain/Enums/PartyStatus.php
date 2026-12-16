<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Enums;

enum PartyStatus: string
{
    case Active = 'active';
    case Archived = 'archived';
}
