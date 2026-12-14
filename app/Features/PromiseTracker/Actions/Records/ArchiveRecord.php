<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Records;

use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class ArchiveRecord
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RecordWriteLock $writeLock) {}

    public function handle(User $user, Record $record): Record
    {
        $record->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $record);

        return DB::transaction(function () use ($user, $record): Record {
            $locked = $this->writeLock->record((string) $record->getKey());
            $locked->loadMissing('profile');
            Gate::forUser($user)->authorize('update', $locked);
            $locked->forceFill(['is_archived' => true])->save();
            $this->activityLogger->record($locked->profile, $user, $locked, 'record_archived', before: ['is_archived' => false], after: ['is_archived' => true]);

            return $locked->refresh();
        });
    }
}
