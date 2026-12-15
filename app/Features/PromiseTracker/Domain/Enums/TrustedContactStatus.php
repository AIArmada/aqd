<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum TrustedContactStatus: string
{
    case Nominated = 'nominated';
    case Verified = 'verified';
    case Revoked = 'revoked';
}
