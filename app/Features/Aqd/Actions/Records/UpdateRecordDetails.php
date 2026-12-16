<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Records;

use App\Features\Aqd\Actions\Data\UpdateRecordDetailsData;
use App\Features\Aqd\Domain\Enums\MoneyEntry;
use App\Features\Aqd\Domain\Enums\MovementStatus;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ActivityLogger;
use App\Features\Aqd\Persistence\ChargeProposalInvalidator;
use App\Features\Aqd\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class UpdateRecordDetails
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RecordWriteLock $writeLock, private readonly ChargeProposalInvalidator $proposalInvalidator) {}

    public function handle(User $user, Record $record, UpdateRecordDetailsData $data): Record
    {
        $record->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $record);

        if ($data->recordId !== $record->getKey()) {
            throw ValidationException::withMessages(['recordId' => 'The record details do not match this record.']);
        }

        return DB::transaction(function () use ($user, $record, $data): Record {
            $lockedRecord = $this->writeLock->record((string) $record->getKey());
            $lockedRecord->loadMissing('profile');
            Gate::forUser($user)->authorize('update', $lockedRecord);

            $obligation = $data->obligationId === null
                ? $lockedRecord->obligations()->oldest('created_at')->oldest('id')->firstOrFail()
                : $lockedRecord->obligations()->whereKey($data->obligationId)->firstOrFail();
            $before = [
                'title' => $lockedRecord->title,
                'due_on' => $obligation->due_on?->toDateString(),
            ];

            $lockedRecord->forceFill(['title' => $data->title])->save();
            Obligation::query()
                ->where('record_id', $lockedRecord->getKey())
                ->update(['title' => $data->title]);
            $obligation->forceFill(['due_on' => $data->dueOn])->save();
            if ($before['due_on'] !== $obligation->due_on?->toDateString()) {
                $obligation->setRelation('record', $lockedRecord);
                $this->invalidatePenaltyProposals($user, $obligation);
            }

            $this->activityLogger->record(
                $lockedRecord->profile,
                $user,
                $lockedRecord,
                'record_details_updated',
                before: $before,
                after: [
                    'title' => $lockedRecord->title,
                    'due_on' => $obligation->refresh()->due_on?->toDateString(),
                ],
            );

            return $lockedRecord->refresh();
        });
    }

    private function invalidatePenaltyProposals(User $user, Obligation $obligation): void
    {
        $proposals = $obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)
            ->where('status', MovementStatus::Proposed->value)->whereNotNull('period_key')->lockForUpdate()->get();
        foreach ($proposals as $proposal) {
            $this->proposalInvalidator->invalidate($obligation, $proposal, $user, 'Due date changed');
        }
    }
}
