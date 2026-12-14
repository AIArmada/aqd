<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Records;

use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class DeleteRecord
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function handle(User $user, Record $record, ?string $restartPartId = null): void
    {
        $record->loadMissing('profile');
        Gate::forUser($user)->authorize('delete', $record);

        DB::transaction(function () use ($user, $record, $restartPartId): void {
            $profile = FinancialProfile::query()->whereKey($record->profile_id)->lockForUpdate()->firstOrFail();
            $lockedRecord = Record::query()
                ->where('profile_id', $profile->getKey())
                ->whereKey($record->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedRecord->loadMissing('profile');
            Gate::forUser($user)->authorize('delete', $lockedRecord);

            $lockedRecord->obligations()->reorder('id')->lockForUpdate()->pluck('id');

            if ($restartPartId !== null && ($lockedRecord->obligations()->count() !== 1 || ! $lockedRecord->obligations()->whereKey($restartPartId)->exists())) {
                throw ValidationException::withMessages(['record' => __('promises.restart_single_part_only')]);
            }

            if (! $lockedRecord->canBeDeleted()) {
                throw ValidationException::withMessages([
                    'record' => __('promises.delete_requirements'),
                ]);
            }

            $this->activityLogger->record(
                $lockedRecord->profile,
                $user,
                $lockedRecord,
                'record_deleted',
                before: [
                    'record_id' => $lockedRecord->getKey(),
                    'title' => $lockedRecord->title,
                ],
            );
            $lockedRecord->delete();
        }, attempts: 3);
    }
}
