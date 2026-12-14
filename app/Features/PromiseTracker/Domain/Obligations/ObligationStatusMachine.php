<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Obligations;

use App\Features\PromiseTracker\Domain\Enums\ClosureReason;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;

final class ObligationStatusMachine
{
    /** @param array<string, int> $balances */
    public function afterConfirmedMovement(ObligationStatus $current, array $balances): ObligationStatus
    {
        if ($this->isSettled($balances)) {
            return ObligationStatus::Settled;
        }

        if (in_array($current, [ObligationStatus::Paused, ObligationStatus::Disputed], true)) {
            return $current;
        }

        return ObligationStatus::Open;
    }

    public function closureReasonForMovement(MoneyEntry $entry): ?ClosureReason
    {
        return match ($entry) {
            MoneyEntry::Payment, MoneyEntry::Collection => ClosureReason::Paid,
            MoneyEntry::Forgiveness => ClosureReason::Forgiven,
            MoneyEntry::WriteOff => ClosureReason::WrittenOff,
            MoneyEntry::Offset => ClosureReason::Offset,
            default => null,
        };
    }

    /** @param array<string, int> $balances */
    public function isSettled(array $balances): bool
    {
        if ($balances === []) {
            return false;
        }

        return array_all($balances, fn ($balance) => ! ($balance !== 0));
    }

    /** @param numeric-string $remaining */
    public function afterQuantityReturn(ObligationStatus $current, string $remaining): ObligationStatus
    {
        if (bccomp($remaining, '0', 4) <= 0) {
            return ObligationStatus::Settled;
        }

        return in_array($current, [ObligationStatus::Paused, ObligationStatus::Disputed], true)
            ? $current
            : ObligationStatus::Open;
    }

    public function afterCommitmentCompletion(): ObligationStatus
    {
        return ObligationStatus::Settled;
    }

    public function afterCommitmentReopened(): ObligationStatus
    {
        return ObligationStatus::Open;
    }
}
