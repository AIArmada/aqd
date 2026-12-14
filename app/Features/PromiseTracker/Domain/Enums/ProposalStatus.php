<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum ProposalStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case CounterProposed = 'counter_proposed';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Withdrawn = 'withdrawn';
    case Expired = 'expired';
    case Superseded = 'superseded';

    public function isOpen(): bool
    {
        return in_array($this, [self::Draft, self::Sent], true);
    }
}
