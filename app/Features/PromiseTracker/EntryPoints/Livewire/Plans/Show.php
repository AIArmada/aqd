<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Plans;

use App\Features\PromiseTracker\Actions\Plans\GeneratePlan;
use App\Features\PromiseTracker\Domain\Enums\PlanStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use App\Features\PromiseTracker\Domain\Queries\PlanProgress;
use App\Features\PromiseTracker\Domain\Queries\PromiseFreeProjection;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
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

    public function mount(FinancialProfile $profile, BudgetPeriod $budgetPeriod): void
    {
        abort_unless($budgetPeriod->profile_id === $profile->getKey(), 404);
        $this->profile = $profile;
        $this->period = $budgetPeriod;
        Gate::authorize('view', $profile);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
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

    public function render(PlanProgress $planProgress, RecordVisibilityQuery $recordVisibilityQuery, PromiseFreeProjection $promiseFreeProjection): View
    {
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

        return view('livewire.plans.show', [
            'plan' => $plan,
            'progress' => $progress,
            'strategies' => PlanStrategy::cases(),
            'projection' => $projection,
            'selectedStrategy' => $strategy,
        ])->layout('layouts.app', ['title' => __('plans.repayment_plan')]);
    }
}
