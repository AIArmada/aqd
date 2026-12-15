<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PromiseSubjectWriter;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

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

            if ($data->parentObligationId !== null) {
                $parent = Obligation::query()->where('record_id', $lockedRecord->getKey())->whereKey($data->parentObligationId)->first();
                if ($parent === null || $parent->kind !== ObligationKind::Recurring || $data->occurrenceSequence === null) {
                    throw ValidationException::withMessages(['obligation' => 'Occurrences can only be generated from a recurring schedule.']);
                }
            }

            $obligation = $lockedRecord->obligations()->create([
                'direction' => $data->direction->value,
                'title' => $data->title ?? $lockedRecord->title,
                'status' => ObligationStatus::Open,
                'subject_type' => $data->subject->type->value,
                'due_on' => $data->dueOn,
                'kind' => ($data->kind ?? ObligationKind::Fixed)->value,
                'parent_obligation_id' => $data->parentObligationId,
                'occurrence_sequence' => $data->occurrenceSequence,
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
