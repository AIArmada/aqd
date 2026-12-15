<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum QuarantineStatus: string
{
    case Pending = 'pending';
    case SignatureChecked = 'signature_checked';
    case Rejected = 'rejected';
}
