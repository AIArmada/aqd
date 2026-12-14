<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MoneyMovement> */
class MoneyMovementFactory extends Factory
{
    #[\Override]
    protected $model = MoneyMovement::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'obligation_id' => Obligation::factory(),
            'entry' => MoneyEntry::OpeningBalance,
            'amount_minor' => 10000,
            'currency' => 'MYR',
            'occurred_on' => today(),
            'status' => MovementStatus::Confirmed,
            'void_reason' => null,
            'note' => null,
            'recorded_by' => User::factory(),
        ];
    }

    public function proposed(): static
    {
        return $this->state(['status' => MovementStatus::Proposed]);
    }
}
