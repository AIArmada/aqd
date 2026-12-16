<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Reminders;

use App\Features\Aqd\Actions\Data\ScheduleReminderData;
use App\Features\Aqd\Domain\Enums\ReminderStatus;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\Reminder;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ActivityLogger;
use App\Features\Aqd\Persistence\RecordWriteLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class ScheduleReminder
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RecordWriteLock $writeLock) {}

    public function handle(User $user, Obligation $obligation, ScheduleReminderData $data): Reminder
    {
        $obligation->loadMissing('record.profile');
        Gate::forUser($user)->authorize('update', $obligation->record);

        return DB::transaction(function () use ($user, $obligation, $data): Reminder {
            $lockedObligation = $this->writeLock->obligation($obligation);
            $lockedObligation->loadMissing('record.profile');
            Gate::forUser($user)->authorize('update', $lockedObligation->record);
            $reminder = $lockedObligation->reminders()->create([
                'remind_on' => Carbon::parse($data->remindOn)->toDateString(),
                'channel' => $data->channel,
                'status' => ReminderStatus::Pending,
                'created_by' => $user->getKey(),
            ]);
            $this->activityLogger->record($lockedObligation->record->profile, $user, $reminder, 'reminder_scheduled', after: ['remind_on' => $reminder->remind_on->toDateString()]);

            return $reminder;
        });
    }
}
