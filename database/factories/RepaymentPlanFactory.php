<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Domain\Enums\PlanStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\RepaymentPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RepaymentPlan> */
class RepaymentPlanFactory extends Factory
{
    #[\Override]
    protected $model = RepaymentPlan::class;

    public function definition(): array
    {
        return [
            'budget_period_id' => BudgetPeriod::factory(),
            'generated_by' => static fn (array $attributes): string => (string) BudgetPeriod::query()->findOrFail((string) $attributes['budget_period_id'])->profile->owner_user_id,
            'status' => PlanStatus::Draft,
            'strategy' => PlanStrategy::DueDate,
            'generated_at' => null,
        ];
    }
}
