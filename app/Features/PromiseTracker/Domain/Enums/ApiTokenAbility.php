<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum ApiTokenAbility: string
{
    case Read = 'read';
    case Write = 'write';
}
