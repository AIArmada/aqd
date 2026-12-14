<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum PartyKind: string
{
    case Individual = 'individual';
    case Organization = 'organization';
    case Group = 'group';
}
