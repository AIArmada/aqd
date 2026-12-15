<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Pre-commitment buffer check for a proposed new outflow.
 *
 * Pure buffer arithmetic over the caller's stated liquid cash, protected
 * essentials and current payable exposure. It assumes the proposed amount is
 * not repaid within the horizon and says nothing about any person's
 * creditworthiness; protected traits and contact data are never inputs.
 */
final readonly class PreLendingAssessment
{
    public function __construct(
        private OutstandingBalance $outstandingBalance,
        private RecordVisibilityQuery $recordVisibilityQuery,
        private RecurrenceSchedule $recurrenceSchedule,
    ) {}

    /**
     * @return array{
     *     currency: string,
     *     horizon_days: int,
     *     liquid_cash_minor: int,
     *     proposed_minor: int,
     *     protected_minor: int,
     *     exposure_minor: int,
     *     beyond_horizon_minor: int,
     *     contingent_exposure_minor: int,
     *     open_payable_count: int,
     *     remaining_buffer_minor: int,
     *     concentration_bps: int,
     *     has_other_currency_exposure: bool,
     *     verdict: string,
     *     assumptions: list<string>,
     * }
     */
    public function assess(User $user, BudgetPeriod $period, int $liquidCashMinor, int $proposedMinor, int $horizonDays): array
    {
        if ($liquidCashMinor < 0 || $proposedMinor <= 0) {
            throw new InvalidArgumentException('Cash inputs must be positive.');
        }

        if ($horizonDays < 1 || $horizonDays > CashFlowOptions::MAX_HORIZON_DAYS) {
            throw new InvalidArgumentException('Horizon must be between 1 and '.CashFlowOptions::MAX_HORIZON_DAYS.' days.');
        }

        $period->loadMissing('profile');
        $exposure = $this->payableExposure($user, $period, $horizonDays);
        $protected = Money::addMinor($period->essential_minor, $period->reserve_minor);
        $remaining = Money::addMinor(Money::addMinor($liquidCashMinor, -$protected), -$proposedMinor);
        $concentration = (int) bcdiv(
            bcmul((string) $proposedMinor, '10000', 0),
            bcadd((string) $proposedMinor, (string) $exposure['total_minor'], 0),
            0,
        );

        $verdict = 'plans.prelending_insufficient';
        if ($remaining >= 0) {
            $verdict = $concentration >= 5000
                ? 'plans.prelending_concentrated'
                : 'plans.prelending_buffer_ok';
        }

        $assumptions = [
            'plans.assumption_prelending_no_repayment',
            'plans.assumption_protected_first',
            'plans.assumption_confirmed_only',
            'plans.prelending_assumption_horizon',
        ];
        if ($exposure['contingent_minor'] > 0) {
            $assumptions[] = 'plans.assumption_contingent_excluded';
        }

        return [
            'currency' => $period->currency,
            'horizon_days' => $horizonDays,
            'liquid_cash_minor' => $liquidCashMinor,
            'proposed_minor' => $proposedMinor,
            'protected_minor' => $protected,
            'exposure_minor' => $exposure['total_minor'],
            'beyond_horizon_minor' => $exposure['beyond_horizon_minor'],
            'contingent_exposure_minor' => $exposure['contingent_minor'],
            'open_payable_count' => $exposure['count'],
            'remaining_buffer_minor' => $remaining,
            'concentration_bps' => $concentration,
            'has_other_currency_exposure' => $exposure['has_other_currency'],
            'verdict' => $verdict,
            'assumptions' => $assumptions,
        ];
    }

    /** @return array{total_minor: int, beyond_horizon_minor: int, contingent_minor: int, count: int, has_other_currency: bool} */
    private function payableExposure(User $user, BudgetPeriod $period, int $horizonDays): array
    {
        $timezone = $period->profile->timezone;
        $horizonEnd = CarbonImmutable::today($timezone)->addDays($horizonDays - 1)->toDateString();
        $visibleRecords = $this->recordVisibilityQuery->forProfile($period->profile, $user)
            ->where('is_archived', false)
            ->select('records.id');
        $obligations = Obligation::query()
            ->whereIn('record_id', $visibleRecords)
            ->where('subject_type', SubjectType::Money->value)
            ->where('status', ObligationStatus::Open->value)
            ->with(['recurrence', 'instalments'])
            ->orderBy('id')
            ->get();
        $balances = $this->outstandingBalance->forObligations($obligations);

        $total = 0;
        $beyondHorizon = 0;
        $contingent = 0;
        $count = 0;
        $hasOtherCurrency = false;
        foreach ($obligations as $obligation) {
            if ($obligation->kind === ObligationKind::Recurring) {
                [$recurringTotal, $recurringOtherCurrency] = $this->recurringExposure($obligation, $period->currency, $horizonEnd, $timezone);
                $hasOtherCurrency = $hasOtherCurrency || $recurringOtherCurrency;
                if ($recurringTotal > 0) {
                    $total = Money::addMinor($total, $recurringTotal);
                    $count++;
                }

                continue;
            }

            foreach ($balances[(string) $obligation->getKey()] ?? [] as $currency => $signedBalance) {
                if ($signedBalance === 0) {
                    continue;
                }
                if ($currency !== $period->currency) {
                    $hasOtherCurrency = true;

                    continue;
                }
                if ($obligation->direction->forBalance($signedBalance) !== Direction::Payable) {
                    continue;
                }

                $amount = abs($signedBalance);
                if (! $obligation->isActive()) {
                    $contingent = Money::addMinor($contingent, $amount);

                    continue;
                }

                $withinHorizon = $this->withinHorizonAmount($obligation, $amount, $period->currency, $horizonEnd);
                if ($withinHorizon > 0) {
                    $total = Money::addMinor($total, $withinHorizon);
                    $count++;
                }
                if ($withinHorizon < $amount) {
                    $beyondHorizon = Money::addMinor($beyondHorizon, $amount - $withinHorizon);
                }
            }
        }

        return ['total_minor' => $total, 'beyond_horizon_minor' => $beyondHorizon, 'contingent_minor' => $contingent, 'count' => $count, 'has_other_currency' => $hasOtherCurrency];
    }

    private function withinHorizonAmount(Obligation $obligation, int $amount, string $currency, string $horizonEnd): int
    {
        $instalments = $obligation->instalments
            ->filter(static fn ($instalment): bool => $instalment->currency === $currency && $instalment->amount_minor > $instalment->paid_minor)
            ->sortBy('due_on')
            ->values();
        if ($instalments->isNotEmpty()) {
            $within = 0;
            $remaining = $amount;
            foreach ($instalments as $instalment) {
                if ($remaining <= 0) {
                    break;
                }
                if ($instalment->due_on->toDateString() > $horizonEnd) {
                    continue;
                }
                $take = min((int) $instalment->amount_minor - (int) $instalment->paid_minor, $remaining);
                $within = Money::addMinor($within, $take);
                $remaining -= $take;
            }

            return $within;
        }

        if ($obligation->due_on === null) {
            return $amount;
        }

        return $obligation->due_on->toDateString() <= $horizonEnd ? $amount : 0;
    }

    /** @return array{0: int, 1: bool} */
    private function recurringExposure(Obligation $obligation, string $currency, string $horizonEnd, string $timezone): array
    {
        $rule = $obligation->recurrence;
        if ($rule === null || $obligation->direction !== Direction::Payable) {
            return [0, $rule !== null && $rule->currency !== $currency];
        }

        $existingSequences = array_values($obligation->occurrences()
            ->whereNotNull('occurrence_sequence')
            ->pluck('occurrence_sequence')
            ->map(static fn (mixed $sequence): int => (int) $sequence)
            ->all());
        $occurrences = $this->recurrenceSchedule->occurrences($rule, $horizonEnd, $rule->generated_through_sequence, $existingSequences, $timezone);
        if ($rule->currency !== $currency) {
            return [0, $occurrences !== []];
        }

        $total = 0;
        foreach ($occurrences as $occurrence) {
            $total = Money::addMinor($total, $rule->occurrence_amount_minor);
        }

        return [$total, false];
    }
}
