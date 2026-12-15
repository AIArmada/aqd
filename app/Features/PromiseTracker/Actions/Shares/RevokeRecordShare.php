<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\RecordShareAccountLink;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class RevokeRecordShare
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RecordWriteLock $writeLock) {}

    public function handle(User $user, RecordShare $share): RecordShare
    {
        $share->loadMissing('record.profile');
        Gate::forUser($user)->authorize('createShare', $share->record);

        return DB::transaction(function () use ($user, $share): RecordShare {
            $record = $this->writeLock->record((string) $share->record_id);
            $locked = RecordShare::query()->where('record_id', $record->getKey())->whereKey($share->getKey())->lockForUpdate()->firstOrFail();
            $locked->loadMissing('record.profile');
            Gate::forUser($user)->authorize('createShare', $locked->record);

            if ($locked->revoked_at !== null) {
                throw ValidationException::withMessages(['share' => 'This share link has already been revoked.']);
            }

            $locked->forceFill(['revoked_at' => now()])->save();
            RecordShareAccountLink::query()
                ->where('record_share_id', $locked->getKey())
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
            $this->activityLogger->record(
                $locked->record->profile,
                $user,
                $locked,
                'record_share_revoked',
                before: ['revoked_at' => null],
                after: ['revoked_at' => $locked->revoked_at?->toIso8601String()],
            );

            return $locked->refresh();
        });
    }
}
