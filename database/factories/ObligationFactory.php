<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Enums\ObligationStatus;
use App\Features\Aqd\Domain\Enums\SubjectType;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\Record;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Obligation>
 */
class ObligationFactory extends Factory
{
    #[\Override]
    protected $model = Obligation::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'record_id' => Record::factory(),
            'direction' => Direction::Payable,
            'title' => fake()->sentence(3),
            'status' => ObligationStatus::Open,
            'subject_type' => SubjectType::Money,
            'due_on' => null,
        ];
    }
}
