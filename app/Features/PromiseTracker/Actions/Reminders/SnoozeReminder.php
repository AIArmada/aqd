<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Reminders;

use App\Features\PromiseTracker\Actions\Data\SnoozeReminderData;
use App\Features\PromiseTracker\Domain\Enums\ReminderStatus;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class SnoozeReminder
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RecordWriteLock $writeLock) {}

    public function handle(User $user, Reminder $reminder, SnoozeReminderData $data): Reminder
    {
        $reminder->loadMissing('obligation.record.profile');
        Gate::forUser($user)->authorize('update', $reminder->obligation->record);
        if (! in_array($reminder->status, [ReminderStatus::Pending, ReminderStatus::Sent, ReminderStatus::Snoozed], true)) {
            throw ValidationException::withMessages(['reminder' => 'Only active reminders can be snoozed.']);
        }

        return DB::transaction(function () use ($user, $reminder, $data): Reminder {
            $obligation = $this->writeLock->obligation($reminder->obligation);
            $locked = Reminder::query()->whereKey($reminder->getKey())->where('obligation_id', $obligation->getKey())->lockForUpdate()->firstOrFail();
            $locked->setRelation('obligation', $obligation);
            $locked->loadMissing('obligation.record.profile');
            Gate::forUser($user)->authorize('update', $locked->obligation->record);
            if (! in_array($locked->status, [ReminderStatus::Pending, ReminderStatus::Sent, ReminderStatus::Snoozed], true)) {
                throw ValidationException::withMessages(['reminder' => 'Only active reminders can be snoozed.']);
            }
            $snoozedUntil = Carbon::parse($data->until)->toDateString();
            $locked->forceFill(['snoozed_until' => $snoozedUntil, 'status' => ReminderStatus::Snoozed])->save();
            $this->activityLogger->record($locked->obligation->record->profile, $user, $locked, 'reminder_snoozed', after: ['snoozed_until' => $snoozedUntil]);

            return $locked->refresh();
        });
    }
}
