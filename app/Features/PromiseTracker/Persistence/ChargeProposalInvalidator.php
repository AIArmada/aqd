<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;

final readonly class ChargeProposalInvalidator
{
    public function __construct(private ActivityLogger $activityLogger) {}

    public function invalidate(Obligation $obligation, MoneyMovement $proposal, ?User $actor, string $reason): void
    {
        $periodKey = $proposal->period_key;
        $proposal->forceFill([
            'status' => MovementStatus::Voided,
            'void_reason' => $reason,
            'period_key' => null,
        ])->save();

        $this->activityLogger->record(
            $obligation->record->profile,
            $actor,
            $proposal,
            'charge_proposal_invalidated',
            before: ['status' => MovementStatus::Proposed->value, 'period_key' => $periodKey],
            after: ['status' => MovementStatus::Voided->value, 'period_key' => null, 'reason' => $reason],
        );
    }
}
