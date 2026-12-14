<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\CompleteCommitmentData;
use App\Features\PromiseTracker\Domain\Enums\ClosureReason;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Obligations\ObligationStatusMachine;
use App\Features\PromiseTracker\Models\CommitmentSubject;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Carbon;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class CompleteCommitment
{
    public function __construct(
        private readonly ObligationStatusMachine $statusMachine,
        private readonly ActivityLogger $activityLogger,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, Obligation $obligation, CompleteCommitmentData $data): CommitmentSubject
    {
        $obligation->loadMissing('record.profile', 'commitmentSubject');
        Gate::forUser($user)->authorize('recordMovement', $obligation);

        return DB::transaction(function () use ($user, $obligation, $data): CommitmentSubject {
            $lockedObligation = $this->writeLock->obligation($obligation);
            $lockedObligation->loadMissing('record.profile', 'commitmentSubject');
            Gate::forUser($user)->authorize('recordMovement', $lockedObligation);

            if ($lockedObligation->subject_type !== SubjectType::Commitment || $lockedObligation->commitmentSubject === null) {
                throw ValidationException::withMessages(['commitment' => 'Only commitment promises can be completed.']);
            }

            $subject = $lockedObligation->commitmentSubject;

            if ($subject->completed_at !== null) {
                throw ValidationException::withMessages(['commitment' => 'This commitment is already complete.']);
            }

            $localToday = today($lockedObligation->record->profile->timezone)->toDateString();
            $completedOn = $data->completedOn ?? $localToday;
            if ($completedOn > $localToday) {
                throw ValidationException::withMessages(['completedOn' => __('promises.history_date_future')]);
            }

            $before = [
                'completed_at' => null,
                'completion_note' => $subject->completion_note,
                'obligation_status' => $lockedObligation->status->value,
            ];
            $subject->forceFill([
                'completed_at' => Carbon::parse($completedOn, 'UTC')->endOfDay(),
                'completion_note' => $data->note,
            ])->save();
            $lockedObligation->forceFill([
                'status' => $this->statusMachine->afterCommitmentCompletion(),
                'closure_reason' => ClosureReason::Completed,
            ])->save();

            $this->activityLogger->record(
                $lockedObligation->record->profile,
                $user,
                $subject,
                'commitment_completed',
                before: $before,
                after: [
                    'completed_at' => $subject->completed_at?->toIso8601String(),
                    'completion_note' => $subject->completion_note,
                    'obligation_status' => $lockedObligation->status->value,
                ],
            );

            return $subject->refresh();
        });
    }
}
