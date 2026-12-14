<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum DisputeAspect: string
{
    case Obligation = 'obligation';
    case Amount = 'amount';
    case Date = 'date';
    case Terms = 'terms';
}
