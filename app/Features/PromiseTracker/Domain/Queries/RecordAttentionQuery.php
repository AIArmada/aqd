<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Models\Record;
use Illuminate\Database\Eloquent\Builder;

final class RecordAttentionQuery
{
    /**
     * @param  Builder<Record>  $records
     * @return Builder<Record>
     */
    public function proposedMovements(Builder $records): Builder
    {
        return $records->where('is_archived', false)
            ->whereHas('obligations.moneyMovements', fn (Builder $movements): Builder => $movements->where('status', MovementStatus::Proposed->value));
    }

    /**
     * @param  Builder<Record>  $records
     * @return Builder<Record>
     */
    public function openReturns(Builder $records): Builder
    {
        return $records->where('is_archived', false)
            ->whereHas('obligations', fn (Builder $obligations): Builder => $obligations
                ->where('status', ObligationStatus::Open->value)
                ->activeKind()
                ->where('subject_type', SubjectType::Quantity->value));
    }

    /**
     * @param  Builder<Record>  $records
     * @return Builder<Record>
     */
    public function unpaidInstalments(Builder $records): Builder
    {
        return $records->where('is_archived', false)
            ->whereHas('obligations', fn (Builder $obligations): Builder => $obligations
                ->where('status', ObligationStatus::Open->value)
                ->activeKind()
                ->whereHas('instalments', fn (Builder $instalments): Builder => $instalments->whereColumn('paid_minor', '<', 'amount_minor')));
    }
}
