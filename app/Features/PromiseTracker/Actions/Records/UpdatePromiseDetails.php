<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Records;

use App\Features\PromiseTracker\Actions\Data\UpdatePromiseDetailsData;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class UpdatePromiseDetails
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RecordWriteLock $writeLock) {}

    public function handle(User $user, Record $record, UpdatePromiseDetailsData $data): Record
    {
        $record->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $record);

        if ($data->recordId !== $record->getKey()) {
            throw ValidationException::withMessages(['recordId' => 'The promise details do not match this record.']);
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
                $this->invalidatePenaltyProposals($user, $lockedRecord, $obligation);
            }

            $this->activityLogger->record(
                $lockedRecord->profile,
                $user,
                $lockedRecord,
                'promise_details_updated',
                before: $before,
                after: [
                    'title' => $lockedRecord->title,
                    'due_on' => $obligation->refresh()->due_on?->toDateString(),
                ],
            );

            return $lockedRecord->refresh();
        });
    }

    private function invalidatePenaltyProposals(User $user, Record $record, Obligation $obligation): void
    {
        $proposals = $obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)
            ->where('status', MovementStatus::Proposed->value)->whereNotNull('period_key')->lockForUpdate()->get();
        foreach ($proposals as $proposal) {
            $periodKey = $proposal->period_key;
            $proposal->forceFill(['status' => MovementStatus::Voided, 'void_reason' => 'Due date changed', 'period_key' => null])->save();
            $this->activityLogger->record($record->profile, $user, $proposal, 'charge_proposal_invalidated',
                before: ['status' => MovementStatus::Proposed->value, 'period_key' => $periodKey],
                after: ['status' => MovementStatus::Voided->value, 'period_key' => null, 'reason' => 'Due date changed']);
        }
    }
}
