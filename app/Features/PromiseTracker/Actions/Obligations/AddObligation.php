<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PromiseSubjectWriter;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class AddObligation
{
    public function __construct(
        private readonly PromiseSubjectWriter $subjectWriter,
        private readonly ActivityLogger $activityLogger,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, Record $record, AddObligationData $data): Obligation
    {
        $record->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $record);

        return DB::transaction(function () use ($user, $record, $data): Obligation {
            $lockedRecord = $this->writeLock->record((string) $record->getKey());
            $lockedRecord->loadMissing('profile');
            Gate::forUser($user)->authorize('update', $lockedRecord);

            $obligation = $lockedRecord->obligations()->create([
                'direction' => $data->direction->value,
                'title' => $lockedRecord->title,
                'status' => ObligationStatus::Open,
                'subject_type' => $data->subject->type->value,
                'due_on' => $data->dueOn,
            ]);
            $this->subjectWriter->handle($user, $obligation, $data->subject, $data->note);
            $this->activityLogger->record(
                $lockedRecord->profile,
                $user,
                $obligation,
                'obligation_added',
                after: [
                    'record_id' => $lockedRecord->getKey(),
                    'obligation_id' => $obligation->getKey(),
                    'subject_type' => $data->subject->type->value,
                    'direction' => $data->direction->value,
                ],
            );

            return $obligation->load(['moneySubject', 'quantitySubject', 'commitmentSubject', 'moneyMovements']);
        });
    }
}
