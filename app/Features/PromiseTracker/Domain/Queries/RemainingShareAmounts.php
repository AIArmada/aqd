<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ShareMode;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\HouseholdSplit;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Remaining per-party share amounts in each obligation's subject currency.
 *
 * Fixed shares use their stored fixed amount and percentage shares use the
 * immutable baseline allocation recorded when the shares were agreed. Only
 * confirmed settlement movements attributed to a party reduce that party's
 * amount; another party's payment never changes these amounts.
 */
final readonly class RemainingShareAmounts
{
    public function __construct(
        private MoneyBalanceQuery $moneyBalanceQuery,
        private HouseholdSplit $shareAllocator,
    ) {}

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
        $ids = array_values($shared->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())->all());
        $balances = $this->moneyBalanceQuery->forObligations($ids);
        $reductions = $this->attributedReductions($shared);

        $remaining = [];
        foreach ($shared as $obligation) {
            $currency = $obligation->moneySubject?->currency;
            if ($currency === null) {
                continue;
            }

            $fallback = null;
            $baselines = [];
            foreach ($obligation->shares as $share) {
                $partyId = (string) $share->party_id;
                if ($share->mode === ShareMode::Fixed) {
                    $baselines[$partyId] = (int) $share->fixed_minor;
                } elseif ($share->baseline_minor !== null) {
                    $baselines[$partyId] = (int) $share->baseline_minor;
                } else {
                    $fallback ??= $this->shareAllocator->custom(
                        abs($balances[(string) $obligation->getKey()][$currency] ?? 0),
                        array_values($obligation->shares->map(static fn ($shareRow): array => [
                            'party_id' => (string) $shareRow->party_id,
                            'share_bps' => (int) $shareRow->share_bps,
                        ])->values()->all()),
                    );
                    $baselines[$partyId] = $fallback[$partyId] ?? 0;
                }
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
