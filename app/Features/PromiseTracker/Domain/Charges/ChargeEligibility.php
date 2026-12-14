<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Charges;

use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use Carbon\CarbonImmutable;

final class ChargeEligibility
{
    public function allows(Obligation $obligation, int $balance): bool
    {
        return $obligation->subject_type === SubjectType::Money
            && $obligation->status === ObligationStatus::Open
            && ! $obligation->record->is_archived
            && ! $obligation->record->profile->is_archived
            && $balance > 0;
    }

    public function penaltyStart(Obligation $obligation, ObligationChargeTerm $terms): ?string
    {
        return $obligation->due_on === null
            ? null
            : CarbonImmutable::parse($obligation->due_on->toDateString())->addDays((int) $terms->grace_days + 1)->toDateString();
    }
}
