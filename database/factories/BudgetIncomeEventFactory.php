<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Models\BudgetIncomeEvent;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BudgetIncomeEvent> */
class BudgetIncomeEventFactory extends Factory
{
    #[\Override]
    protected $model = BudgetIncomeEvent::class;

    public function definition(): array
    {
        return [
            'budget_period_id' => BudgetPeriod::factory(),
            'occurred_on' => today()->toDateString(),
            'amount_minor' => 100000,
            'currency' => 'MYR',
            'label' => 'Salary',
        ];
    }
}
