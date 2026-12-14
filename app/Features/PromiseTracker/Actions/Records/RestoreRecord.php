<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Records;

use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class RestoreRecord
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
            $locked->forceFill(['is_archived' => false])->save();
            $this->activityLogger->record($locked->profile, $user, $locked, 'record_restored', before: ['is_archived' => true], after: ['is_archived' => false]);

            return $locked->refresh();
        });
    }
}
