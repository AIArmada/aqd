<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Exact deterministic daily cash forecast for one budget period.
 *
 * Read-only: it never writes ledger entries, never invents repayments and
 * never converts currencies. Only confirmed balances in the period currency
 * become dated requirements; proposed movements and disputed or paused
 * obligations stay in explicitly labelled uncertain buckets. Expected
 * receivables are excluded unless the caller explicitly opts in.
 */
final readonly class CashFlowForecast
{
    public function __construct(
        private OutstandingBalance $outstandingBalance,
        private RecordVisibilityQuery $recordVisibilityQuery,
        private RecurrenceSchedule $recurrenceSchedule,
    ) {}

    /**
     * @return array{
     *     currency: string,
     *     starts_on: string,
     *     ends_on: string,
     *     observed_as_of: string,
     *     latest_activity_on: string|null,
     *     starting_cash_minor: int,
     *     protected_minor: int,
     *     total_income_minor: int,
     *     total_required_minor: int,
     *     minimum_balance_minor: int,
     *     feasible: bool,
     *     first_shortfall_on: string|null,
     *     shortfall_dates: list<string>,
     *     days: list<array{date: string, income_minor: int, required_minor: int, balance_minor: int, shortfall: bool}>,
     *     undated_commitments_minor: int,
     *     undated_shortfall_minor: int,
     *     beyond_horizon_minor: int,
     *     paused_minor: int,
     *     disputed_minor: int,
     *     contingent_exposure_minor: int,
     *     contingent_receivables_minor: int,
     *     conditional_exposure_minor: int,
     *     conditional_receivables_minor: int,
     *     recurring_commitments_minor: int,
     *     contractual_minimums_minor: int,
     *     ending_balance_minor: int,
     *     expected_receivables_minor: int,
     *     proposed_receivables_minor: int,
     *     included_receipts_minor: int,
     *     other_currency_commitments: array<string, int>,
     *     other_currency_receivables: array<string, int>,
     *     assumptions: list<string>,
     * }
     */
    public function forPeriod(User $user, BudgetPeriod $period, ?CashFlowOptions $options = null): array
    {
        $options ??= CashFlowOptions::defaults();
        $period->loadMissing('profile');
        $timezone = $period->profile->timezone;
        $today = $options->asOfDate ?? today($timezone)->toDateString();
        $start = max($period->starts_on->toDateString(), $today);
        $periodEnd = $period->ends_on->toDateString();
        $horizonEnd = $options->horizonDays > 0
            ? CarbonImmutable::parse($start, $timezone)->addDays($options->horizonDays - 1)->toDateString()
            : $periodEnd;
        $end = min($periodEnd, $horizonEnd);

        $empty = $this->emptyResult($period->currency, $start, $end, $today, $options->startingCashMinor);
        if ($start > $end) {
            $empty['assumptions'][] = 'plans.assumption_period_ended';

            return $empty;
        }

        $obligations = $this->openMoneyObligations($user, $period);
        $balances = $this->outstandingBalance->forObligations($obligations);
        $obligationIds = array_values($obligations->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())->all());
        $instalments = $this->unpaidInstalments($obligationIds);

        $requiredByDate = [];
        $receiptsByDate = [];
        $result = $empty;
        $existingSequences = [];
        foreach ($obligations as $obligation) {
            if ($obligation->parent_obligation_id !== null && $obligation->occurrence_sequence !== null) {
                $existingSequences[(string) $obligation->parent_obligation_id][] = $obligation->occurrence_sequence;
            }
        }
        foreach ($obligations as $obligation) {
            $this->accumulateObligation($obligation, $balances[(string) $obligation->getKey()] ?? [], $period->currency, $start, $end, $instalments[(string) $obligation->getKey()] ?? [], $options->includeExpectedReceipts, $requiredByDate, $receiptsByDate, $result);
            if ($obligation->kind === ObligationKind::Recurring) {
                $this->accumulateRecurrence($obligation, $existingSequences[(string) $obligation->getKey()] ?? [], $period->currency, $start, $end, $timezone, $options->includeExpectedReceipts, $requiredByDate, $receiptsByDate, $result);
            }
        }

        $incomeByDate = $this->incomeByDate($period, $start, $end, $options);
        foreach ($receiptsByDate as $date => $receipts) {
            $incomeByDate[$date] = Money::addMinor($incomeByDate[$date] ?? 0, $receipts);
        }
        ksort($incomeByDate);
        $result['protected_minor'] = Money::addMinor($period->essential_minor, $period->reserve_minor);
        $result['total_income_minor'] = Money::sumMinor($incomeByDate);
        $result['contractual_minimums_minor'] = Money::sumMinor($requiredByDate);
        $result['total_required_minor'] = Money::addMinor($result['contractual_minimums_minor'], $result['protected_minor']);
        $result['latest_activity_on'] = $this->latestActivityOn($obligationIds);
        $result['assumptions'] = $this->assumptions($period, $options, $incomeByDate !== [], $result);

        $balance = Money::addMinor($options->startingCashMinor, -$result['protected_minor']);
        $date = CarbonImmutable::parse($start, $timezone);
        $last = CarbonImmutable::parse($end, $timezone);
        $minimum = null;
        while ($date->lte($last)) {
            $key = $date->toDateString();
            $income = $incomeByDate[$key] ?? 0;
            $required = $requiredByDate[$key] ?? 0;
            $balance = Money::addMinor(Money::addMinor($balance, $income), -$required);
            $minimum = $minimum === null ? $balance : min($minimum, $balance);
            $shortfall = $balance < 0;
            if ($shortfall) {
                $result['shortfall_dates'][] = $key;
            }
            $result['days'][] = [
                'date' => $key,
                'income_minor' => $income,
                'required_minor' => $required,
                'balance_minor' => $balance,
                'shortfall' => $shortfall,
            ];
            $date = $date->addDay();
        }

        $result['minimum_balance_minor'] = $minimum ?? $balance;
        $result['ending_balance_minor'] = $balance;
        $result['undated_shortfall_minor'] = max(0, $result['undated_commitments_minor'] - max(0, $balance));
        $result['feasible'] = $result['shortfall_dates'] === [] && $result['undated_shortfall_minor'] === 0;
        $result['first_shortfall_on'] = $result['shortfall_dates'][0] ?? null;
        if ($result['undated_shortfall_minor'] > 0 && ! in_array('plans.assumption_undated_in_feasibility', $result['assumptions'], true)) {
            $result['assumptions'][] = 'plans.assumption_undated_in_feasibility';
        }
        ksort($result['other_currency_commitments']);
        ksort($result['other_currency_receivables']);

        /** @var array{currency: string, starts_on: string, ends_on: string, observed_as_of: string, latest_activity_on: string|null, starting_cash_minor: int, protected_minor: int, total_income_minor: int, total_required_minor: int, minimum_balance_minor: int, feasible: bool, first_shortfall_on: string|null, shortfall_dates: list<string>, days: list<array{date: string, income_minor: int, required_minor: int, balance_minor: int, shortfall: bool}>, undated_commitments_minor: int, undated_shortfall_minor: int, beyond_horizon_minor: int, paused_minor: int, disputed_minor: int, contingent_exposure_minor: int, contingent_receivables_minor: int, conditional_exposure_minor: int, conditional_receivables_minor: int, recurring_commitments_minor: int, contractual_minimums_minor: int, ending_balance_minor: int, expected_receivables_minor: int, proposed_receivables_minor: int, included_receipts_minor: int, other_currency_commitments: array<string, int>, other_currency_receivables: array<string, int>, assumptions: list<string>} $result */
        return $result;
    }

    /**
     * @param  array<string, int>  $balances
     * @param  list<array{due_on: string, outstanding_minor: int, currency: string}>  $obligationInstalments
     * @param  array<string, int>  $requiredByDate
     * @param  array<string, int>  $receiptsByDate
     * @param  array<string, mixed>  $result
     */
    private function accumulateObligation(
        Obligation $obligation,
        array $balances,
        string $currency,
        string $start,
        string $end,
        array $obligationInstalments,
        bool $includeExpectedReceipts,
        array &$requiredByDate,
        array &$receiptsByDate,
        array &$result,
    ): void {
        foreach ($balances as $balanceCurrency => $signedBalance) {
            if ($signedBalance === 0) {
                continue;
            }
            $amount = abs($signedBalance);
            $isPayable = $obligation->direction->forBalance($signedBalance) === Direction::Payable;
            if ($balanceCurrency !== $currency) {
                $bucket = $isPayable ? 'other_currency_commitments' : 'other_currency_receivables';
                $result[$bucket][$balanceCurrency] = Money::addMinor(
                    $result[$bucket][$balanceCurrency] ?? 0,
                    $amount
                );

                continue;
            }

            if ($obligation->kind === ObligationKind::Recurring) {
                continue;
            }

            if (! $obligation->isActive()) {
                $bucket = match ($obligation->kind) {
                    ObligationKind::Contingent => $isPayable ? 'contingent_exposure_minor' : 'contingent_receivables_minor',
                    default => $isPayable ? 'conditional_exposure_minor' : 'conditional_receivables_minor',
                };
                $result[$bucket] = Money::addMinor($result[$bucket], $amount);

                continue;
            }

            if ($obligation->status === ObligationStatus::Paused) {
                $result['paused_minor'] = Money::addMinor($result['paused_minor'], $amount);

                continue;
            }
            if ($obligation->status === ObligationStatus::Disputed) {
                $result['disputed_minor'] = Money::addMinor($result['disputed_minor'], $amount);

                continue;
            }

            if (! $isPayable) {
                $this->accumulateReceivable($obligation, $amount, $start, $end, $includeExpectedReceipts, $receiptsByDate, $result);

                continue;
            }

            $this->accumulatePayable($obligation, $amount, $start, $end, $obligationInstalments, $currency, $requiredByDate, $result);
        }
    }

    /**
     * @param  list<int>  $existingSequences
     * @param  array<string, int>  $requiredByDate
     * @param  array<string, int>  $receiptsByDate
     * @param  array<string, mixed>  $result
     */
    private function accumulateRecurrence(
        Obligation $obligation,
        array $existingSequences,
        string $currency,
        string $start,
        string $end,
        string $timezone,
        bool $includeExpectedReceipts,
        array &$requiredByDate,
        array &$receiptsByDate,
        array &$result,
    ): void {
        $rule = $obligation->recurrence;
        if ($rule === null) {
            return;
        }

        $occurrences = $this->recurrenceSchedule->occurrences($rule, $end, $rule->generated_through_sequence, $existingSequences, $timezone);
        foreach ($occurrences as $occurrence) {
            $amount = $rule->occurrence_amount_minor;
            $date = max($occurrence['due_on'], $start);
            if ($rule->currency !== $currency) {
                $bucket = $obligation->direction === Direction::Payable ? 'other_currency_commitments' : 'other_currency_receivables';
                $result[$bucket][$rule->currency] = Money::addMinor($result[$bucket][$rule->currency] ?? 0, $amount);

                continue;
            }

            if ($obligation->status === ObligationStatus::Paused) {
                $result['paused_minor'] = Money::addMinor($result['paused_minor'], $amount);

                continue;
            }
            if ($obligation->status === ObligationStatus::Disputed) {
                $result['disputed_minor'] = Money::addMinor($result['disputed_minor'], $amount);

                continue;
            }
            if ($obligation->status !== ObligationStatus::Open) {
                continue;
            }

            if ($obligation->direction === Direction::Payable) {
                $requiredByDate[$date] = Money::addMinor($requiredByDate[$date] ?? 0, $amount);
                $result['recurring_commitments_minor'] = Money::addMinor($result['recurring_commitments_minor'], $amount);

                continue;
            }

            $result['expected_receivables_minor'] = Money::addMinor($result['expected_receivables_minor'], $amount);
            if ($includeExpectedReceipts) {
                $receiptsByDate[$date] = Money::addMinor($receiptsByDate[$date] ?? 0, $amount);
                $result['included_receipts_minor'] = Money::addMinor($result['included_receipts_minor'], $amount);
            }
        }
    }

    /**
     * @param  array<string, int>  $receiptsByDate
     * @param  array<string, mixed>  $result
     */
    private function accumulateReceivable(
        Obligation $obligation,
        int $amount,
        string $start,
        string $end,
        bool $includeExpectedReceipts,
        array &$receiptsByDate,
        array &$result,
    ): void {
        $hasProposed = $obligation->moneyMovements
            ->where('status', MovementStatus::Proposed)
            ->isNotEmpty();
        if ($hasProposed) {
            $result['proposed_receivables_minor'] = Money::addMinor($result['proposed_receivables_minor'], $amount);

            return;
        }

        $result['expected_receivables_minor'] = Money::addMinor($result['expected_receivables_minor'], $amount);

        if (! $includeExpectedReceipts) {
            return;
        }

        $dueOn = $obligation->due_on?->toDateString();
        if ($dueOn === null || $dueOn > $end) {
            return;
        }

        $date = max($dueOn, $start);
        $receiptsByDate[$date] = Money::addMinor($receiptsByDate[$date] ?? 0, $amount);
        $result['included_receipts_minor'] = Money::addMinor($result['included_receipts_minor'], $amount);
    }

    /**
     * @param  list<array{due_on: string, outstanding_minor: int, currency: string}>  $obligationInstalments
     * @param  array<string, int>  $requiredByDate
     * @param  array<string, mixed>  $result
     */
    private function accumulatePayable(
        Obligation $obligation,
        int $amount,
        string $start,
        string $end,
        array $obligationInstalments,
        string $currency,
        array &$requiredByDate,
        array &$result,
    ): void {
        $dated = array_values(array_filter(
            $obligationInstalments,
            static fn (array $instalment): bool => $instalment['currency'] === $currency && $instalment['outstanding_minor'] > 0
        ));
        usort($dated, static fn (array $left, array $right): int => $left['due_on'] <=> $right['due_on']);

        if ($dated === []) {
            $dueOn = $obligation->due_on?->toDateString();
            if ($dueOn === null) {
                $result['undated_commitments_minor'] = Money::addMinor($result['undated_commitments_minor'], $amount);

                return;
            }
            if ($dueOn > $end) {
                $result['beyond_horizon_minor'] = Money::addMinor($result['beyond_horizon_minor'], $amount);

                return;
            }

            $date = max($dueOn, $start);
            $requiredByDate[$date] = Money::addMinor($requiredByDate[$date] ?? 0, $amount);

            return;
        }

        $remaining = $amount;
        foreach ($dated as $instalment) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($instalment['outstanding_minor'], $remaining);
            $remaining -= $take;
            if ($instalment['due_on'] > $end) {
                $result['beyond_horizon_minor'] = Money::addMinor($result['beyond_horizon_minor'], $take);

                continue;
            }
            $date = max($instalment['due_on'], $start);
            $requiredByDate[$date] = Money::addMinor($requiredByDate[$date] ?? 0, $take);
        }

        if ($remaining > 0) {
            $result['undated_commitments_minor'] = Money::addMinor($result['undated_commitments_minor'], $remaining);
        }
    }

    /** @return array<string, int> */
    private function incomeByDate(BudgetPeriod $period, string $start, string $end, CashFlowOptions $options): array
    {
        $incomeByDate = [];
        foreach ($period->incomeEvents()->whereBetween('occurred_on', [$start, $end])->orderBy('occurred_on')->orderBy('id')->get() as $event) {
            if ($event->currency !== $period->currency) {
                continue;
            }
            $amount = $event->amount_minor;
            if ($options->incomeReductionBps > 0) {
                $amount = (int) bcdiv(bcmul((string) $amount, (string) (10000 - $options->incomeReductionBps), 0), '10000', 0);
            }
            $key = $event->occurred_on->toDateString();
            $incomeByDate[$key] = Money::addMinor($incomeByDate[$key] ?? 0, $amount);
        }

        if ($options->extraIncomeMinor > 0) {
            $incomeByDate[$start] = Money::addMinor($incomeByDate[$start] ?? 0, $options->extraIncomeMinor);
        }

        ksort($incomeByDate);

        return $incomeByDate;
    }

    /** @return EloquentCollection<int, Obligation> */
    private function openMoneyObligations(User $user, BudgetPeriod $period): EloquentCollection
    {
        $visibleRecords = $this->recordVisibilityQuery->forProfile($period->profile, $user)
            ->where('is_archived', false)
            ->select('records.id');

        return Obligation::query()
            ->whereIn('record_id', $visibleRecords)
            ->where('subject_type', SubjectType::Money->value)
            ->whereIn('status', [ObligationStatus::Open->value, ObligationStatus::Paused->value, ObligationStatus::Disputed->value])
            ->with(['recurrence', 'moneyMovements' => fn ($movements) => $movements->where('status', MovementStatus::Proposed->value)->select('id', 'obligation_id', 'status')])
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  list<string>  $obligationIds
     * @return array<string, list<array{due_on: string, outstanding_minor: int, currency: string}>>
     */
    private function unpaidInstalments(array $obligationIds): array
    {
        $instalments = [];
        foreach (array_chunk($obligationIds, 1000) as $ids) {
            $rows = DB::table('instalments')
                ->whereIn('obligation_id', $ids)
                ->whereColumn('paid_minor', '<', 'amount_minor')
                ->orderBy('obligation_id')
                ->orderBy('sequence')
                ->get(['obligation_id', 'due_on', 'amount_minor', 'paid_minor', 'currency']);

            foreach ($rows as $row) {
                $instalments[(string) $row->obligation_id][] = [
                    'due_on' => (string) $row->due_on,
                    'outstanding_minor' => (int) $row->amount_minor - (int) $row->paid_minor,
                    'currency' => (string) $row->currency,
                ];
            }
        }

        return $instalments;
    }

    /** @param list<string> $obligationIds */
    private function latestActivityOn(array $obligationIds): ?string
    {
        $latest = null;
        foreach (array_chunk($obligationIds, 1000) as $ids) {
            $chunkLatest = MoneyMovement::query()
                ->whereIn('obligation_id', $ids)
                ->where('status', MovementStatus::Confirmed->value)
                ->max('occurred_on');
            if ($chunkLatest !== null && ($latest === null || (string) $chunkLatest > $latest)) {
                $latest = (string) $chunkLatest;
            }
        }

        return $latest;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<string>
     */
    private function assumptions(BudgetPeriod $period, CashFlowOptions $options, bool $hasDatedIncome, array $result): array
    {
        $assumptions = [
            'plans.assumption_confirmed_only',
            'plans.assumption_protected_first',
            'plans.assumption_no_fx',
        ];

        if (! $hasDatedIncome && $options->extraIncomeMinor === 0) {
            $assumptions[] = 'plans.assumption_no_dated_income';
        } else {
            $assumptions[] = 'plans.assumption_dated_income_only';
        }

        if ($options->includeExpectedReceipts) {
            $assumptions[] = 'plans.assumption_receipts_included';
        } else {
            $assumptions[] = 'plans.assumption_receipts_excluded';
        }

        if ($options->extraIncomeMinor > 0) {
            $assumptions[] = 'plans.assumption_extra_income';
        }

        if ($options->incomeReductionBps > 0) {
            $assumptions[] = 'plans.assumption_reduced_income';
        }

        if (($result['undated_commitments_minor'] ?? 0) > 0) {
            $assumptions[] = 'plans.assumption_undated_excluded';
        }

        if (($result['other_currency_commitments'] ?? []) !== []) {
            $assumptions[] = 'plans.assumption_other_currencies_excluded';
        }

        if (($result['paused_minor'] ?? 0) > 0 || ($result['disputed_minor'] ?? 0) > 0) {
            $assumptions[] = 'plans.assumption_paused_disputed_excluded';
        }

        if (($result['contingent_exposure_minor'] ?? 0) > 0 || ($result['conditional_exposure_minor'] ?? 0) > 0
            || ($result['contingent_receivables_minor'] ?? 0) > 0 || ($result['conditional_receivables_minor'] ?? 0) > 0) {
            $assumptions[] = 'plans.assumption_contingent_excluded';
        }

        if (($result['recurring_commitments_minor'] ?? 0) > 0) {
            $assumptions[] = 'plans.assumption_recurring_included';
        }

        return $assumptions;
    }

    /**
     * @return array{
     *     currency: string,
     *     starts_on: string,
     *     ends_on: string,
     *     observed_as_of: string,
     *     latest_activity_on: string|null,
     *     starting_cash_minor: int,
     *     protected_minor: int,
     *     total_income_minor: int,
     *     total_required_minor: int,
     *     minimum_balance_minor: int,
     *     feasible: bool,
     *     first_shortfall_on: string|null,
     *     shortfall_dates: list<string>,
     *     days: list<array{date: string, income_minor: int, required_minor: int, balance_minor: int, shortfall: bool}>,
     *     undated_commitments_minor: int,
     *     undated_shortfall_minor: int,
     *     beyond_horizon_minor: int,
     *     paused_minor: int,
     *     disputed_minor: int,
     *     contingent_exposure_minor: int,
     *     contingent_receivables_minor: int,
     *     conditional_exposure_minor: int,
     *     conditional_receivables_minor: int,
     *     recurring_commitments_minor: int,
     *     contractual_minimums_minor: int,
     *     ending_balance_minor: int,
     *     expected_receivables_minor: int,
     *     proposed_receivables_minor: int,
     *     included_receipts_minor: int,
     *     other_currency_commitments: array<string, int>,
     *     other_currency_receivables: array<string, int>,
     *     assumptions: list<string>,
     * }
     */
    private function emptyResult(string $currency, string $start, string $end, string $today, int $startingCash): array
    {
        return [
            'currency' => $currency,
            'starts_on' => $start,
            'ends_on' => $end,
            'observed_as_of' => $today,
            'latest_activity_on' => null,
            'starting_cash_minor' => $startingCash,
            'protected_minor' => 0,
            'total_income_minor' => 0,
            'total_required_minor' => 0,
            'minimum_balance_minor' => $startingCash,
            'feasible' => true,
            'first_shortfall_on' => null,
            'shortfall_dates' => [],
            'days' => [],
            'undated_commitments_minor' => 0,
            'undated_shortfall_minor' => 0,
            'beyond_horizon_minor' => 0,
            'paused_minor' => 0,
            'disputed_minor' => 0,
            'contingent_exposure_minor' => 0,
            'contingent_receivables_minor' => 0,
            'conditional_exposure_minor' => 0,
            'conditional_receivables_minor' => 0,
            'recurring_commitments_minor' => 0,
            'contractual_minimums_minor' => 0,
            'ending_balance_minor' => $startingCash,
            'expected_receivables_minor' => 0,
            'proposed_receivables_minor' => 0,
            'included_receipts_minor' => 0,
            'other_currency_commitments' => [],
            'other_currency_receivables' => [],
            'assumptions' => [],
        ];
    }
}
