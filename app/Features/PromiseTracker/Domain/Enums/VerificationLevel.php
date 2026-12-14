<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum VerificationLevel: string
{
    case Unverified = 'unverified';
    case Reported = 'reported';
    case MutuallyConfirmed = 'mutually_confirmed';
    case ExternalVerified = 'external_verified';
}
