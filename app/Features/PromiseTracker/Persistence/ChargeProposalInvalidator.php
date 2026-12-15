<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;

final readonly class ChargeProposalInvalidator
{
    public const string DISMISSED_REASON = 'Dismissed proposal';

    public function __construct(private ActivityLogger $activityLogger) {}

    public function invalidateAll(Obligation $obligation, ?User $actor, string $reason): void
    {
        $proposals = $obligation->moneyMovements()
            ->where('status', MovementStatus::Proposed->value)
            ->whereIn('entry', [MoneyEntry::Charge->value, MoneyEntry::InterestCharge->value, MoneyEntry::ProfitCharge->value, MoneyEntry::Fee->value, MoneyEntry::Penalty->value])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($proposals as $proposal) {
            $this->invalidate($obligation, $proposal, $actor, $reason);
        }
    }

    public function releaseChangedDismissal(Obligation $obligation, MoneyMovement $movement): void
    {
        $periodKey = $movement->period_key;
        $movement->forceFill(['period_key' => null])->save();
        $this->activityLogger->record(
            $obligation->record->profile,
            null,
            $movement,
            'dismissed_charge_context_changed',
            before: ['period_key' => $periodKey],
            after: ['period_key' => null],
        );
    }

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
