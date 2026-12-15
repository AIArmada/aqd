<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum ProposalKind: string
{
    case DueDateExtension = 'due_date_extension';
    case Pause = 'pause';
    case PartialForgiveness = 'partial_forgiveness';
    case RevisedInstalments = 'revised_instalments';
    case ReducedCharge = 'reduced_charge';
    case AlternateSettlement = 'alternate_settlement';
    case TriPartySettlement = 'tri_party_settlement';
}
