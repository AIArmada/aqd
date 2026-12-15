<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum ObligationKind: string
{
    case Fixed = 'fixed';
    case Recurring = 'recurring';
    case Conditional = 'conditional';
    case Contingent = 'contingent';

    public function requiresActivation(): bool
    {
        return in_array($this, [self::Conditional, self::Contingent], true);
    }
}
