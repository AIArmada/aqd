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
use App\Features\PromiseTracker\Persistence\SubmissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class AddObligation
{
    public function __construct(
        private readonly PromiseSubjectWriter $subjectWriter,
        private readonly ActivityLogger $activityLogger,
        private readonly RecordWriteLock $writeLock,
        private readonly SubmissionKeys $submissions,
    ) {}

    public function handle(User $user, Record $record, AddObligationData $data, ?string $submissionKey = null): Obligation
    {
        $record->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $record);

        return DB::transaction(function () use ($user, $record, $data, $submissionKey): Obligation {
            $lockedRecord = $this->writeLock->record((string) $record->getKey());
            $lockedRecord->loadMissing('profile');
            Gate::forUser($user)->authorize('update', $lockedRecord);

            return $this->submissions->run(
                $user,
                $lockedRecord->profile,
                'obligation.add',
                $submissionKey,
                [
                    'record_id' => (string) $lockedRecord->getKey(),
                    'direction' => $data->direction->value,
                    'due_on' => $data->dueOn,
                    'note' => $data->note,
                    'title' => $data->title,
                    'kind' => $data->kind?->value,
                    'parent_obligation_id' => $data->parentObligationId,
                    'occurrence_sequence' => $data->occurrenceSequence,
                    'subject' => [
                        'type' => $data->subject->type->value,
                        'amount_minor' => $data->subject->amountMinor,
                        'currency' => $data->subject->currency,
                        'quantity_name' => $data->subject->quantityName,
                        'quantity_total' => $data->subject->quantityTotal,
                        'quantity_unit' => $data->subject->quantityUnit,
                        'is_fractionable' => $data->subject->isFractionable,
                        'done_criteria' => $data->subject->doneCriteria,
                    ],
                ],
                function () use ($user, $lockedRecord, $data): Obligation {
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
                },
                fn (Obligation $obligation): array => ['obligation_id' => (string) $obligation->getKey()],
                function (array $stored) use ($user, $lockedRecord): Obligation {
                    Gate::forUser($user)->authorize('update', $lockedRecord);

                    return Obligation::query()
                        ->where('record_id', $lockedRecord->getKey())
                        ->whereKey($stored['obligation_id'])
                        ->with(['moneySubject', 'quantitySubject', 'commitmentSubject', 'moneyMovements'])
                        ->firstOrFail();
                },
            );
        });
    }
}
