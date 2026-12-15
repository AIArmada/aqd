<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Domain\Enums\DueAdjustment;
use App\Features\PromiseTracker\Domain\Enums\RecurrenceFrequency;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationRecurrence;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ObligationRecurrence> */
class ObligationRecurrenceFactory extends Factory
{
    #[\Override]
    protected $model = ObligationRecurrence::class;

    public function definition(): array
    {
        return [
            'obligation_id' => Obligation::factory(),
            'frequency' => RecurrenceFrequency::Monthly,
            'interval_count' => 1,
            'due_adjustment' => DueAdjustment::None,
            'occurrence_amount_minor' => 50000,
            'currency' => 'MYR',
            'start_on' => today()->toDateString(),
            'end_on' => null,
            'generated_through_sequence' => 0,
        ];
    }
}
