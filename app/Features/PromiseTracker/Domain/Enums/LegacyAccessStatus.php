<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum LegacyAccessStatus: string
{
    case Requested = 'requested';
    case UnderReview = 'under_review';
    case Approved = 'approved';
    case Denied = 'denied';
    case Revoked = 'revoked';
    case Expired = 'expired';

    public function isOpen(): bool
    {
        return in_array($this, [self::Requested, self::UnderReview, self::Approved], true);
    }
}
