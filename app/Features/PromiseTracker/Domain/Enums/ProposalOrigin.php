<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum ProposalOrigin: string
{
    case Profile = 'profile';
    case Guest = 'guest';
}
