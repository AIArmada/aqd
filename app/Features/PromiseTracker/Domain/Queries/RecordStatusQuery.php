<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Models\Record;

final class RecordStatusQuery
{
    public function forRecord(Record $record): ObligationStatus
    {
        return $this->fromStatuses($record->obligations()->pluck('status'));
    }

    /** @param iterable<ObligationStatus|string> $values */
    public function fromStatuses(iterable $values): ObligationStatus
    {
        $statuses = collect($values)->map(static fn (mixed $status): ObligationStatus => $status instanceof ObligationStatus ? $status : ObligationStatus::from((string) $status));

        if ($statuses->isNotEmpty() && $statuses->every(
            static fn (ObligationStatus $status): bool => $status === ObligationStatus::Settled,
        )) {
            return ObligationStatus::Settled;
        }

        if ($statuses->contains(ObligationStatus::Disputed)) {
            return ObligationStatus::Disputed;
        }

        if ($statuses->contains(ObligationStatus::Paused)) {
            return ObligationStatus::Paused;
        }

        return ObligationStatus::Open;
    }
}
