<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Records;

use App\Features\Aqd\Actions\Data\SaveNoteData;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ActivityLogger;
use App\Features\Aqd\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class SaveNote
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RecordWriteLock $writeLock) {}

    public function handle(User $user, Record $record, SaveNoteData $data): Record
    {
        $record->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $record);

        return DB::transaction(function () use ($user, $record, $data): Record {
            $lockedRecord = $this->writeLock->record((string) $record->getKey());
            $lockedRecord->loadMissing('profile');
            Gate::forUser($user)->authorize('update', $lockedRecord);
            $before = ['note' => $lockedRecord->note];

            $lockedRecord->forceFill(['note' => $data->note])->save();
            $this->activityLogger->record(
                $lockedRecord->profile,
                $user,
                $lockedRecord,
                'record_note_saved',
                before: $before,
                after: ['note' => $lockedRecord->note],
            );

            return $lockedRecord->refresh();
        });
    }
}
