<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Quantities;

use App\Features\PromiseTracker\Actions\Data\CorrectQuantityReturnData;
use App\Features\PromiseTracker\Domain\Enums\ClosureReason;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Obligations\ObligationStatusMachine;
use App\Features\PromiseTracker\Domain\Quantities\QuantityValidator;
use App\Features\PromiseTracker\Domain\Queries\OutstandingQuantity;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use App\Features\PromiseTracker\Persistence\SubmissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class CorrectQuantityReturn
{
    public function __construct(
        private readonly OutstandingQuantity $outstandingQuantity,
        private readonly ObligationStatusMachine $statusMachine,
        private readonly QuantityValidator $quantityValidator,
        private readonly ActivityLogger $activityLogger,
        private readonly RecordWriteLock $writeLock,
        private readonly SubmissionKeys $submissions,
    ) {}

    public function handle(User $user, QuantityReturn $quantityReturn, CorrectQuantityReturnData $data, ?string $submissionKey = null): QuantityReturn
    {
        $quantityReturn->loadMissing('obligation.record.profile');
        Gate::forUser($user)->authorize('recordMovement', $quantityReturn->obligation);

        return DB::transaction(function () use ($user, $quantityReturn, $data, $submissionKey): QuantityReturn {
            $obligation = $this->writeLock->obligation($quantityReturn->obligation);
            $obligation->loadMissing('record.profile', 'quantitySubject');
            Gate::forUser($user)->authorize('recordMovement', $obligation);

            return $this->submissions->run(
                $user,
                $obligation->record->profile,
                'quantity.correct',
                $submissionKey,
                [
                    'return_id' => (string) $quantityReturn->getKey(),
                    'quantity' => $data->quantity,
                    'returned_on' => $data->returnedOn,
                    'note' => $data->note,
                    'reason' => $data->reason,
                ],
                function () use ($user, $quantityReturn, $obligation, $data): QuantityReturn {
                    if ($obligation->record->is_archived) {
                        throw ValidationException::withMessages(['return' => __('promises.restore_before_recording')]);
                    }

                    $lockedReturn = $obligation->quantityReturns()
                        ->whereKey($quantityReturn->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($lockedReturn->getRawOriginal('status') !== MovementStatus::Confirmed->value) {
                        throw ValidationException::withMessages(['return' => 'Only confirmed returns can be corrected.']);
                    }

                    if ($obligation->subject_type !== SubjectType::Quantity || $obligation->quantitySubject === null) {
                        throw ValidationException::withMessages(['return' => 'Only quantity returns can be corrected.']);
                    }

                    if ($data->returnedOn > today($obligation->record->profile->timezone)->toDateString()) {
                        throw ValidationException::withMessages(['returnedOn' => __('promises.history_date_future')]);
                    }

                    $before = $this->outstandingQuantity->forObligation($obligation);
                    $lockedReturn->forceFill([
                        'status' => MovementStatus::Voided,
                        'void_reason' => $data->reason,
                    ])->save();
                    $afterVoid = $this->outstandingQuantity->forObligation($obligation);
                    $quantity = $this->quantityValidator->assertCanReturn(
                        $obligation->quantitySubject,
                        $data->quantity,
                        $afterVoid['remaining'],
                    );
                    $replacement = $obligation->quantityReturns()->create([
                        'quantity' => $quantity,
                        'occurred_on' => $data->returnedOn,
                        'note' => $data->note,
                        'status' => MovementStatus::Confirmed,
                        'recorded_by' => $user->getKey(),
                    ]);
                    $after = $this->outstandingQuantity->forObligation($obligation);
                    $nextStatus = $this->statusMachine->afterQuantityReturn($obligation->status, $after['remaining']);
                    $obligation->forceFill([
                        'status' => $nextStatus,
                        'closure_reason' => $nextStatus === ObligationStatus::Settled ? ClosureReason::Completed : null,
                    ])->save();

                    $this->activityLogger->record(
                        $obligation->record->profile,
                        $user,
                        $replacement,
                        'quantity_return_corrected',
                        before: [
                            'return_id' => $lockedReturn->getKey(),
                            'reason' => $data->reason,
                            'position' => $before,
                        ],
                        after: [
                            'replacement_id' => $replacement->getKey(),
                            'position' => $after,
                            'obligation_status' => $obligation->status->value,
                        ],
                    );

                    return $replacement;
                },
                fn (QuantityReturn $replacement): array => ['replacement_id' => (string) $replacement->getKey()],
                function (array $stored) use ($user, $obligation): QuantityReturn {
                    $fresh = Obligation::query()->whereKey($obligation->getKey())->with('record.profile')->firstOrFail();
                    Gate::forUser($user)->authorize('recordMovement', $fresh);

                    return QuantityReturn::query()->where('obligation_id', $fresh->getKey())->whereKey($stored['replacement_id'])->firstOrFail();
                },
            );
        });
    }
}
