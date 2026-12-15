<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Plans;

use App\Features\PromiseTracker\Actions\Data\AddBudgetIncomeData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Plans\AddBudgetIncome;
use App\Features\PromiseTracker\Actions\Plans\GeneratePlan;
use App\Features\PromiseTracker\Actions\Plans\RemoveBudgetIncome;
use App\Features\PromiseTracker\Actions\Proposals\CreateRecordProposal;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Domain\Queries\CashFlowForecast;
use App\Features\PromiseTracker\Domain\Queries\MoneyBalanceQuery;
use App\Features\PromiseTracker\Domain\Queries\PlanInsights;
use App\Features\PromiseTracker\Domain\Queries\PlanProgress;
use App\Features\PromiseTracker\Domain\Queries\PreLendingAssessment;
use App\Features\PromiseTracker\Domain\Queries\PromiseFreeProjection;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Domain\Queries\RecoveryAssessment;
use App\Features\PromiseTracker\Domain\Queries\ScenarioComparison;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RepaymentPlan;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

final class Show extends Component
{
    public FinancialProfile $profile;

    public BudgetPeriod $period;

    public string $strategy = PlanStrategy::DueDate->value;

    public string $incomeDate = '';

    public string $incomeAmount = '';

    public string $incomeLabel = '';

    public string $startingCash = '';

    public string $extraIncome = '';

    public string $incomeReduction = '';

    public bool $includeReceipts = false;

    public string $liquidCash = '';

    public string $proposedAmount = '';

    public string $horizonDays = '';

    public string $incomeSubmissionKey = '';

    public function mount(FinancialProfile $profile, BudgetPeriod $budgetPeriod): void
    {
        abort_unless($budgetPeriod->profile_id === $profile->getKey(), 404);
        $this->profile = $profile;
        $this->period = $budgetPeriod;
        Gate::authorize('view', $profile);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $this->incomeDate = today($profile->timezone)->toDateString();
        $savedStrategy = $budgetPeriod->repaymentPlans()
            ->generatedBy($user)
            ->whereIn('status', [PlanStatus::Active->value, PlanStatus::Infeasible->value])
            ->latest('created_at')
            ->value('strategy');
        $strategy = $savedStrategy instanceof PlanStrategy
            ? $savedStrategy
            : PlanStrategy::tryFrom((string) $savedStrategy);
        $this->strategy = ($strategy ?? PlanStrategy::DueDate)->value;
    }

    public function generate(GeneratePlan $generatePlan): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $strategy = PlanStrategy::tryFrom($this->strategy);
        if ($strategy === null) {
            throw ValidationException::withMessages(['strategy' => __('plans.invalid_strategy')]);
        }
        $generatePlan->handle($user, $this->period, $strategy);
        $this->period->refresh();
        session()->flash('plan-generated', true);
    }

    public function addIncome(AddBudgetIncome $addBudgetIncome): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $addBudgetIncome->handle($user, $this->period, AddBudgetIncomeData::fromInput([
            'occurredOn' => $this->incomeDate,
            'amount' => $this->incomeAmount,
            'label' => $this->incomeLabel,
        ], $this->period->currency), $this->incomeSubmissionKey !== '' ? $this->incomeSubmissionKey : $this->incomeSubmissionKey = (string) Str::uuid());
        $this->incomeSubmissionKey = (string) Str::uuid();
        $this->reset(['incomeAmount', 'incomeLabel']);
        $this->period->refresh();
        session()->flash('income-added', true);
    }

    public function removeIncome(string $incomeId, RemoveBudgetIncome $removeBudgetIncome): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $income = $this->period->incomeEvents()->whereKey($incomeId)->firstOrFail();
        $removeBudgetIncome->handle($user, $this->period, $income);
        $this->period->refresh();
    }

    public function preparePauseProposal(string $obligationId, CreateRecordProposal $createProposal, RecoveryAssessment $recoveryAssessment, CashFlowForecast $forecast): void
    {
        abort_unless(Str::isUuid($obligationId), 404);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('view', $this->profile);

        $recovery = $recoveryAssessment->forPeriod($user, $this->period);
        if (! $recovery['in_recovery']) {
            throw ValidationException::withMessages(['proposal' => __('plans.prepare_pause_unavailable')]);
        }

        $visibleRecordIds = app(RecordVisibilityQuery::class)->forUser(Record::query(), $user)->select('records.id');
        $obligation = Obligation::query()
            ->whereIn('record_id', $visibleRecordIds)
            ->whereKey($obligationId)
            ->where('status', ObligationStatus::Open->value)
            ->activeKind()
            ->firstOrFail();

        $shortfallOn = $recovery['first_shortfall_on'] ?? '—';
        foreach ($forecast->forPeriod($user, $this->period)['days'] as $day) {
            if ($day['shortfall'] && $day['required_minor'] > 0) {
                $shortfallOn = $day['date'];
                break;
            }
        }

        $createProposal->handle($user, $obligation, CreateRecordProposalData::fromInput([
            'kind' => ProposalKind::Pause->value,
            'send' => false,
            'rationale' => __('plans.pause_proposal_rationale', ['date' => $shortfallOn]),
        ]));
        session()->flash('proposal-prepared', true);
    }

    public function render(
        PlanProgress $planProgress,
        RecordVisibilityQuery $recordVisibilityQuery,
        PromiseFreeProjection $promiseFreeProjection,
        CashFlowForecast $forecast,
        ScenarioComparison $scenarios,
        RecoveryAssessment $recovery,
        PreLendingAssessment $preLending,
        PlanInsights $insights,
        MoneyBalanceQuery $moneyBalances,
    ): View {
        abort_unless($this->period->profile_id === $this->profile->getKey(), 404);
        Gate::authorize('view', $this->profile);

        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $visibleRecordIds = $recordVisibilityQuery
            ->forUser(Record::query(), $user)
            ->select('records.id');
        $visibleObligationIds = Obligation::query()
            ->whereIn('record_id', $visibleRecordIds)
            ->select('obligations.id');
        $plan = $this->period->repaymentPlans()
            ->generatedBy($user)
            ->whereIn('status', [PlanStatus::Active->value, PlanStatus::Infeasible->value])
            ->with([
                'allocations' => function (Relation $allocations) use ($visibleObligationIds): void {
                    $allocations->whereIn('obligation_id', $visibleObligationIds);
                },
                'allocations.obligation',
            ])
            ->latest('created_at')
            ->first();

        /** @var array<string, array{planned_minor: int, paid_minor: int}> $progress */
        $progress = $plan instanceof RepaymentPlan ? $planProgress->forPlan($plan) : [];
        $strategy = PlanStrategy::tryFrom($this->strategy) ?? ($plan->strategy ?? PlanStrategy::DueDate);
        $projection = $promiseFreeProjection->forPeriod($user, $this->period, $strategy);
        $options = CashFlowOptions::fromInput([
            'startingCashMinor' => $this->majorToMinor($this->startingCash) ?? 0,
            'extraIncomeMinor' => $this->majorToMinor($this->extraIncome) ?? 0,
            'incomeReductionBps' => $this->percentToBps($this->incomeReduction) ?? 0,
            'includeExpectedReceipts' => $this->includeReceipts,
        ]);
        $cashFlow = $forecast->forPeriod($user, $this->period, $options);
        $comparison = $scenarios->forPeriod($user, $this->period, $options, $options->extraIncomeMinor, $options->incomeReductionBps);
        $recoveryResult = $recovery->forPeriod($user, $this->period, $options);

        return view('livewire.plans.show', [
            'plan' => $plan,
            'planInfeasible' => $plan instanceof RepaymentPlan && $plan->status === PlanStatus::Infeasible,
            'progress' => $progress,
            'strategies' => PlanStrategy::cases(),
            'projection' => $projection,
            'selectedStrategy' => $strategy,
            'cashFlow' => $cashFlow,
            'comparison' => $comparison,
            'recovery' => $recoveryResult,
            'shortfallObligations' => $recoveryResult['in_recovery'] ? $this->shortfallObligations($user, $visibleObligationIds, $cashFlow['days'], $moneyBalances) : collect(),
            'preLending' => $this->preLendingResult($user, $preLending),
            'planInsights' => $insights->forPeriod($user, $this->period),
            'incomeEvents' => $this->period->incomeEvents()->get(),
        ])->layout('layouts.app', ['title' => __('plans.repayment_plan')]);
    }

    /**
     * Visible open payables whose next due date falls on or before the first
     * shortfall day that carries a dated requirement — the obligations a
     * pause proposal could address.
     *
     * @param  list<array{date: string, income_minor: int, required_minor: int, balance_minor: int, shortfall: bool}>  $days
     * @return EloquentCollection<int, Obligation>
     */
    private function shortfallObligations(User $user, mixed $visibleObligationIds, array $days, MoneyBalanceQuery $moneyBalances): EloquentCollection
    {
        $firstShortfallOn = null;
        foreach ($days as $day) {
            if ($day['shortfall'] && $day['required_minor'] > 0) {
                $firstShortfallOn = $day['date'];
                break;
            }
        }
        if ($firstShortfallOn === null) {
            return new EloquentCollection;
        }

        $obligations = Obligation::query()
            ->whereIn('obligations.id', $visibleObligationIds)
            ->where('subject_type', SubjectType::Money->value)
            ->where('status', ObligationStatus::Open->value)
            ->activeKind()
            ->with([
                'record' => fn ($record) => $record->select(['id', 'title']),
                'instalments' => fn ($instalments) => $instalments->whereColumn('paid_minor', '<', 'amount_minor')->orderBy('sequence')->limit(1),
                'moneySubject',
            ])
            ->get()
            ->filter(function (Obligation $obligation) use ($firstShortfallOn): bool {
                $firstInstalment = $obligation->instalments->first();
                $date = $firstInstalment !== null ? $firstInstalment->due_on : $obligation->due_on;

                return $date !== null && $date->toDateString() <= $firstShortfallOn;
            })
            ->values();

        if ($obligations->isEmpty()) {
            return $obligations;
        }

        $balances = $moneyBalances->forObligations(array_values($obligations->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())->all()));

        return $obligations->filter(function (Obligation $obligation) use ($balances): bool {
            $balance = $balances[(string) $obligation->getKey()][$this->period->currency] ?? 0;

            return $balance > 0 && $obligation->direction->forBalance($balance) === Direction::Payable;
        })->take(10)->values();
    }

    /** @return array<string, mixed>|null */
    private function preLendingResult(User $user, PreLendingAssessment $preLending): ?array
    {
        $liquid = $this->majorToMinor($this->liquidCash);
        $proposed = $this->majorToMinor($this->proposedAmount);
        $horizon = $this->horizonDays === '' ? null : filter_var($this->horizonDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => CashFlowOptions::MAX_HORIZON_DAYS]]);

        if ($liquid === null || $proposed === null || $proposed <= 0 || ! is_int($horizon)) {
            return null;
        }

        return $preLending->assess($user, $this->period, $liquid, $proposed, $horizon);
    }

    private function majorToMinor(string $value): ?int
    {
        if (trim($value) === '') {
            return null;
        }

        try {
            return Money::parseMajor(trim($value), $this->period->currency)->amountMinor;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function percentToBps(string $value): ?int
    {
        if (trim($value) === '') {
            return null;
        }

        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/D', trim($value), $matches) !== 1) {
            return null;
        }

        $bps = ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '0', 2, '0');

        return $bps >= 0 && $bps <= 10000 ? $bps : null;
    }
}
