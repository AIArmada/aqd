<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum EntitlementStatus: string
{
    case Active = 'active';
    case Trialing = 'trialing';
    case GracePeriod = 'grace_period';
    case PastDue = 'past_due';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function isEntitled(): bool
    {
        return in_array($this, [self::Active, self::Trialing, self::GracePeriod], true);
    }
}
