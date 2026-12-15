<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum EntitlementTier: string
{
    case Free = 'free';
    case Plus = 'plus';
    case Family = 'family';
    case Legacy = 'legacy';

    public function isPaid(): bool
    {
        return $this !== self::Free;
    }
}
