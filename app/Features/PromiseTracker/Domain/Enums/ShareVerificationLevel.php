<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum ShareVerificationLevel: string
{
    case Claimed = 'claimed';
    case Verified = 'verified';

    public function isVerified(): bool
    {
        return $this === self::Verified;
    }
}
