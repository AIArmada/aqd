<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\Aqd\Domain\Enums\ReminderChannel;
use App\Features\Aqd\Domain\Enums\ReminderStatus;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\Reminder;
use App\Features\Aqd\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Reminder> */
class ReminderFactory extends Factory
{
    #[\Override]
    protected $model = Reminder::class;

    public function definition(): array
    {
        return [
            'obligation_id' => Obligation::factory(),
            'remind_on' => today()->addDay(),
            'snoozed_until' => null,
            'channel' => ReminderChannel::Database,
            'status' => ReminderStatus::Pending,
            'created_by' => User::factory(),
        ];
    }
}
