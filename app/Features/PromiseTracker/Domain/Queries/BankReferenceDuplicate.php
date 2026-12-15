<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\MoneyMovement;

/**
 * Whether movements already recorded in a profile represent the same bank
 * transaction as a candidate movement.
 *
 * A bank transaction is identified by its trimmed source reference, amount,
 * currency and value date within one profile. Split allocations of a single
 * capture share one import row and are summed as one transaction; legs of
 * the candidate's own import row never count against it. References reused
 * on other dates or for other amounts are distinct transfers.
 */
final readonly class BankReferenceDuplicate
{
    public function exists(
        string $profileId,
        string $reference,
        int $amountMinor,
        string $currency,
        string $occurredOn,
        ?string $excludeMovementId = null,
        ?string $excludeImportRowId = null,
        bool $includeProposed = false,
    ): bool {
        $reference = trim($reference);
        if ($reference === '') {
            return false;
        }

        $candidates = MoneyMovement::query()
            ->join('obligations', 'obligations.id', '=', 'money_movements.obligation_id')
            ->join('records', 'records.id', '=', 'obligations.record_id')
            ->where('records.profile_id', $profileId)
            ->whereRaw('trim(money_movements.source_reference) = ?', [$reference])
            ->where('money_movements.currency', $currency)
            ->whereDate('money_movements.occurred_on', $occurredOn)
            ->where('money_movements.status', '!=', MovementStatus::Voided->value)
            ->when(! $includeProposed, fn ($query) => $query->where('money_movements.status', MovementStatus::Confirmed->value))
            ->when($excludeMovementId !== null, fn ($query) => $query->where('money_movements.id', '!=', $excludeMovementId))
            ->select(['money_movements.amount_minor', 'money_movements.calculation'])
            ->get();

        $groupSums = [];
        foreach ($candidates as $candidate) {
            $importRowId = $candidate->calculation['import_row_id'] ?? null;
            $importRowId = is_string($importRowId) && $importRowId !== '' ? $importRowId : null;
            if ($importRowId !== null && $excludeImportRowId !== null && $importRowId === $excludeImportRowId) {
                continue;
            }
            if ($importRowId === null) {
                if ((int) $candidate->amount_minor === $amountMinor) {
                    return true;
                }

                continue;
            }
            $groupSums[$importRowId] = Money::addMinor($groupSums[$importRowId] ?? 0, (int) $candidate->amount_minor);
        }

        return in_array($amountMinor, $groupSums, true);
    }
}
