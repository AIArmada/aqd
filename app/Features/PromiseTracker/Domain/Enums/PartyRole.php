<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum PartyRole: string
{
    case Counterparty = 'counterparty';
    case Guarantor = 'guarantor';
}
