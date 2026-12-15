<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Charges\AnnualRate;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Domain\Planning\PlanOrdering;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;

/**
 * Deterministic side-by-side decision support.
 *
 * Strategy horizons reuse PromiseFreeProjection, daily feasibility reuses
 * CashFlowForecast and funding order reuses PlanOrdering: this class only
 * composes the canonical engines over explicit what-if variants. Proposed
 * plans stay private estimates; nothing here accepts terms or moves money.
 */
final readonly class ScenarioComparison
{
    public function __construct(
        private CashFlowForecast $forecast,
        private PromiseFreeProjection $projection,
        private OutstandingBalance $outstandingBalance,
        private RecordVisibilityQuery $recordVisibilityQuery,
        private PlanOrdering $planOrdering,
    ) {}

    /**
     * @return array{
     *     strategies: list<array{strategy: string, payoff_order: list<array{obligation_id: string, title: string}>, months_to_free: int|null, total_estimated_charges_minor: int}>,
     *     variants: list<array{key: string, feasible: bool, minimum_balance_minor: int, first_shortfall_on: string|null, shortfall_count: int, total_income_minor: int, total_required_minor: int}>,
     * }
     */
    public function forPeriod(User $user, BudgetPeriod $period, CashFlowOptions $base, int $extraIncomeMinor = 0, int $incomeReductionBps = 0): array
    {
        $candidates = $this->payoffCandidates($user, $period);
        $titles = [];
        foreach ($candidates as $candidate) {
            $titles[$candidate['obligation_id']] = $candidate['title'];
        }
        $strategies = [];
        foreach (PlanStrategy::cases() as $strategy) {
            $projection = $this->projection->forPeriod($user, $period, $strategy);
            $strategies[] = [
                'strategy' => $strategy->value,
                'payoff_order' => array_map(static fn (string $id): array => [
                    'obligation_id' => $id,
                    'title' => $titles[$id] ?? $id,
                ], $this->planOrdering->rank($candidates, $strategy)),
                'months_to_free' => $projection['months_to_free'],
                'total_estimated_charges_minor' => $projection['total_estimated_charges_minor'],
            ];
        }

        $variantOptions = ['base' => $base, 'with_receipts' => $base->with(['includeExpectedReceipts' => true])];
        if ($extraIncomeMinor > 0) {
            $variantOptions['with_extra_income'] = $base->with(['extraIncomeMinor' => $extraIncomeMinor]);
        }
        if ($incomeReductionBps > 0) {
            $variantOptions['with_reduced_income'] = $base->with(['incomeReductionBps' => $incomeReductionBps]);
        }

        $variants = [];
        foreach ($variantOptions as $key => $options) {
            $forecast = $this->forecast->forPeriod($user, $period, $options);
            $variants[] = [
                'key' => $key,
                'feasible' => $forecast['feasible'],
                'minimum_balance_minor' => $forecast['minimum_balance_minor'],
                'first_shortfall_on' => $forecast['first_shortfall_on'],
                'shortfall_count' => count($forecast['shortfall_dates']),
                'total_income_minor' => $forecast['total_income_minor'],
                'total_required_minor' => $forecast['total_required_minor'],
            ];
        }

        return ['strategies' => $strategies, 'variants' => $variants];
    }

    /** @return list<array{obligation_id: string, title: string, balance_minor: int, due_on: int|null, annual_rate: string}> */
    private function payoffCandidates(User $user, BudgetPeriod $period): array
    {
        $visibleRecords = $this->recordVisibilityQuery->forProfile($period->profile, $user)
            ->where('is_archived', false)
            ->select('records.id');
        $obligations = Obligation::query()
            ->whereIn('record_id', $visibleRecords)
            ->where('subject_type', SubjectType::Money->value)
            ->where('status', ObligationStatus::Open->value)
            ->activeKind()
            ->with(['chargeTerms', 'moneySubject'])
            ->orderBy('id')
            ->get();
        $balances = $this->outstandingBalance->forObligations($obligations);

        $candidates = [];
        foreach ($obligations as $obligation) {
            $signedBalance = $balances[(string) $obligation->getKey()][$period->currency] ?? 0;
            if ($obligation->direction->forBalance($signedBalance) !== Direction::Payable || $signedBalance === 0) {
                continue;
            }
            $originalDirection = $signedBalance > 0;
            $candidates[] = [
                'obligation_id' => (string) $obligation->getKey(),
                'title' => (string) $obligation->title,
                'balance_minor' => abs($signedBalance),
                'due_on' => $originalDirection ? $obligation->due_on?->getTimestamp() : null,
                'annual_rate' => $originalDirection && $obligation->moneySubject?->currency === $period->currency
                    ? AnnualRate::fromTerms($obligation->chargeTerms)
                    : '0',
            ];
        }

        return $candidates;
    }
}
