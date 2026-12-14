<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Models\MoneySubject;
use App\Features\PromiseTracker\Models\Obligation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MoneySubject> */
class MoneySubjectFactory extends Factory
{
    #[\Override]
    protected $model = MoneySubject::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['obligation_id' => Obligation::factory(), 'currency' => 'MYR'];
    }
}
