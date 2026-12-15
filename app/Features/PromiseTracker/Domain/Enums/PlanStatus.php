<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum PlanStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Infeasible = 'infeasible';
    case Superseded = 'superseded';
}
