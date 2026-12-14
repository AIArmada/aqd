<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Plans;

use App\Features\PromiseTracker\Actions\Data\AddBudgetIncomeData;
use App\Features\PromiseTracker\Actions\Plans\AddBudgetIncome;
use App\Features\PromiseTracker\Actions\Plans\GeneratePlan;
use App\Features\PromiseTracker\Actions\Plans\RemoveBudgetIncome;
use App\Features\PromiseTracker\Domain\Enums\PlanStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Domain\Queries\CashFlowForecast;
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
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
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
            ->where('status', PlanStatus::Active->value)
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
        ], $this->period->currency));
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

    public function render(
        PlanProgress $planProgress,
        RecordVisibilityQuery $recordVisibilityQuery,
        PromiseFreeProjection $promiseFreeProjection,
        CashFlowForecast $forecast,
        ScenarioComparison $scenarios,
        RecoveryAssessment $recovery,
        PreLendingAssessment $preLending,
        PlanInsights $insights,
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
            ->where('status', PlanStatus::Active->value)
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

        return view('livewire.plans.show', [
            'plan' => $plan,
            'progress' => $progress,
            'strategies' => PlanStrategy::cases(),
            'projection' => $projection,
            'selectedStrategy' => $strategy,
            'cashFlow' => $cashFlow,
            'comparison' => $comparison,
            'recovery' => $recovery->forPeriod($user, $this->period, $options),
            'preLending' => $this->preLendingResult($user, $preLending),
            'planInsights' => $insights->forPeriod($user, $this->period),
            'incomeEvents' => $this->period->incomeEvents()->get(),
        ])->layout('layouts.app', ['title' => __('plans.repayment_plan')]);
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
