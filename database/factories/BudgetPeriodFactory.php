<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BudgetPeriod> */
class BudgetPeriodFactory extends Factory
{
    #[\Override]
    protected $model = BudgetPeriod::class;

    public function definition(): array
    {
        return [
            'profile_id' => FinancialProfile::factory(),
            'starts_on' => today()->startOfMonth(),
            'ends_on' => today()->endOfMonth(),
            'income_minor' => 100000,
            'essential_minor' => 50000,
            'reserve_minor' => 10000,
            'currency' => 'MYR',
        ];
    }
}
