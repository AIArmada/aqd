<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Records;

use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class SetRecordHandoverDisclosure
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, Record $record, bool $shared): Record
    {
        $record->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $record);

        return DB::transaction(function () use ($user, $record, $shared): Record {
            $locked = $this->writeLock->record((string) $record->getKey());
            $locked->loadMissing('profile');
            Gate::forUser($user)->authorize('update', $locked);

            if ($locked->is_handover_shared === $shared) {
                return $locked;
            }

            $locked->forceFill(['is_handover_shared' => $shared])->save();
            $this->activityLogger->record(
                $locked->profile,
                $user,
                $locked,
                $shared ? 'record_handover_disclosure_enabled' : 'record_handover_disclosure_disabled',
                after: ['is_handover_shared' => $shared],
            );

            return $locked->refresh();
        });
    }
}
