<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Remaining per-party share amounts in each obligation's subject currency.
 *
 * Every share carries the immutable baseline allocation recorded when the
 * shares were agreed (for fixed shares it equals the fixed amount). Only
 * confirmed settlement movements attributed to a party reduce that party's
 * amount; another party's payment never changes these amounts.
 */
final readonly class RemainingShareAmounts
{
    /**
     * @param  EloquentCollection<int, Obligation>  $obligations
     * @return array<string, array<string, int>> Obligation id, then party id, then remaining minor units.
     */
    public function forObligations(EloquentCollection $obligations): array
    {
        $shared = $obligations->filter(static fn (Obligation $obligation): bool => $obligation->subject_type === SubjectType::Money
            && $obligation->shares->isNotEmpty());
        if ($shared->isEmpty()) {
            return [];
        }

        $shared->loadMissing('moneySubject');
        $reductions = $this->attributedReductions($shared);

        $remaining = [];
        foreach ($shared as $obligation) {
            if ($obligation->moneySubject === null) {
                continue;
            }

            $baselines = [];
            foreach ($obligation->shares as $share) {
                $baselines[(string) $share->party_id] = (int) $share->baseline_minor;
            }

            $amounts = [];
            foreach ($baselines as $partyId => $baseline) {
                $reduced = $reductions[(string) $obligation->getKey()][$partyId] ?? 0;
                $amounts[$partyId] = max(0, $baseline - $reduced);
            }
            $remaining[(string) $obligation->getKey()] = $amounts;
        }

        return $remaining;
    }

    /**
     * Confirmed attributed reductions replayed in ledger order, keyed by
     * obligation id then party id. A movement only reduces a share when it
     * moved the running balance toward zero at the time it was recorded.
     *
     * @param  EloquentCollection<int, Obligation>  $obligations
     * @return array<string, array<string, int>>
     */
    private function attributedReductions(EloquentCollection $obligations): array
    {
        $directions = $obligations->mapWithKeys(static fn (Obligation $obligation): array => [(string) $obligation->getKey() => $obligation->direction]);
        $currencies = $obligations->mapWithKeys(static fn (Obligation $obligation): array => [(string) $obligation->getKey() => $obligation->moneySubject?->currency]);
        $running = [];
        $reductions = [];

        MoneyMovement::query()
            ->whereIn('obligation_id', $directions->keys()->all())
            ->where('status', MovementStatus::Confirmed->value)
            ->select(['obligation_id', 'party_id', 'currency', 'entry', 'amount_minor', 'occurred_on'])
            ->orderBy('obligation_id')
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->chunk(1000, function ($movements) use ($directions, $currencies, &$running, &$reductions): void {
                foreach ($movements as $movement) {
                    $obligationId = (string) $movement->obligation_id;
                    if ((string) $movement->currency !== $currencies[$obligationId]) {
                        continue;
                    }

                    $before = $running[$obligationId] ?? 0;
                    $signed = $movement->entry->signedEffectForBalance($directions[$obligationId], $before);
                    $amount = (int) $movement->amount_minor;
                    $running[$obligationId] = Money::addMinor($before, $signed * $amount);
                    if ($movement->party_id === null) {
                        continue;
                    }
                    $reduces = $before > 0 ? $signed < 0 : ($before < 0 ? $signed > 0 : false);
                    if ($reduces && in_array($movement->entry, [MoneyEntry::Payment, MoneyEntry::Collection, MoneyEntry::Forgiveness, MoneyEntry::WriteOff, MoneyEntry::Offset], true)) {
                        $partyId = (string) $movement->party_id;
                        $reductions[$obligationId][$partyId] = Money::addMinor($reductions[$obligationId][$partyId] ?? 0, $amount);
                    }
                }
            });

        return $reductions;
    }
}
