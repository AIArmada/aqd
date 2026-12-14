<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\QuantitySubject;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<QuantitySubject> */
class QuantitySubjectFactory extends Factory
{
    #[\Override]
    protected $model = QuantitySubject::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'obligation_id' => Obligation::factory(),
            'name' => fake()->word(),
            'total' => '1.0000',
            'unit' => 'item',
            'is_fractionable' => false,
        ];
    }
}
