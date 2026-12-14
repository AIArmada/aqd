<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Models\ExchangeRate;
use App\Features\PromiseTracker\Models\FinancialProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExchangeRate> */
class ExchangeRateFactory extends Factory
{
    #[\Override]
    protected $model = ExchangeRate::class;

    public function definition(): array
    {
        return [
            'profile_id' => FinancialProfile::factory(),
            'from_currency' => 'USD',
            'to_currency' => 'MYR',
            'rate' => '4.70000000',
            'rated_on' => today(),
            'source' => 'user',
        ];
    }
}
