<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Quantities;

use App\Features\PromiseTracker\Actions\Data\RecordQuantityReturnData;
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

final readonly class ReturnQuantity
{
    public function __construct(
        private readonly OutstandingQuantity $outstandingQuantity,
        private readonly ObligationStatusMachine $statusMachine,
        private readonly QuantityValidator $quantityValidator,
        private readonly ActivityLogger $activityLogger,
        private readonly RecordWriteLock $writeLock,
        private readonly SubmissionKeys $submissions,
    ) {}

    public function handle(User $user, Obligation $obligation, RecordQuantityReturnData $data, ?string $submissionKey = null): QuantityReturn
    {
        $obligation->loadMissing('record.profile', 'quantitySubject');
        Gate::forUser($user)->authorize('recordMovement', $obligation);

        return DB::transaction(function () use ($user, $obligation, $data, $submissionKey): QuantityReturn {
            $lockedObligation = $this->writeLock->obligation($obligation);
            $lockedObligation->loadMissing('record.profile', 'quantitySubject');
            Gate::forUser($user)->authorize('recordMovement', $lockedObligation);

            return $this->submissions->run(
                $user,
                $lockedObligation->record->profile,
                'quantity.return',
                $submissionKey,
                [
                    'obligation_id' => (string) $lockedObligation->getKey(),
                    'quantity' => $data->quantity,
                    'returned_on' => $data->returnedOn,
                    'note' => $data->note,
                ],
                function () use ($user, $lockedObligation, $data): QuantityReturn {
                    if ($lockedObligation->record->is_archived) {
                        throw ValidationException::withMessages(['quantity' => __('promises.restore_before_recording')]);
                    }

                    if ($lockedObligation->subject_type !== SubjectType::Quantity || $lockedObligation->quantitySubject === null) {
                        throw ValidationException::withMessages(['quantity' => 'Only quantity promises can record returns.']);
                    }

                    if ($data->returnedOn > today($lockedObligation->record->profile->timezone)->toDateString()) {
                        throw ValidationException::withMessages(['returnedOn' => __('promises.history_date_future')]);
                    }

                    $position = $this->outstandingQuantity->forObligation($lockedObligation);
                    $quantity = $this->quantityValidator->assertCanReturn(
                        $lockedObligation->quantitySubject,
                        $data->quantity,
                        $position['remaining'],
                    );

                    $before = [
                        'returned' => $position['returned'],
                        'obligation_status' => $lockedObligation->status->value,
                    ];
                    $quantityReturn = $lockedObligation->quantityReturns()->create([
                        'quantity' => $quantity,
                        'occurred_on' => $data->returnedOn,
                        'note' => $data->note,
                        'status' => MovementStatus::Confirmed,
                        'recorded_by' => $user->getKey(),
                    ]);
                    $after = $this->outstandingQuantity->forObligation($lockedObligation);
                    $nextStatus = $this->statusMachine->afterQuantityReturn($lockedObligation->status, $after['remaining']);
                    $lockedObligation->forceFill([
                        'status' => $nextStatus,
                        'closure_reason' => $nextStatus === ObligationStatus::Settled ? ClosureReason::Completed : null,
                    ])->save();

                    $this->activityLogger->record(
                        $lockedObligation->record->profile,
                        $user,
                        $quantityReturn,
                        'quantity_return_recorded',
                        before: $before,
                        after: [
                            'quantity' => $quantity,
                            'returned' => $after['returned'],
                            'obligation_status' => $lockedObligation->status->value,
                        ],
                    );

                    return $quantityReturn;
                },
                fn (QuantityReturn $quantityReturn): array => ['return_id' => (string) $quantityReturn->getKey()],
                function (array $stored) use ($user, $lockedObligation): QuantityReturn {
                    $fresh = Obligation::query()->whereKey($lockedObligation->getKey())->with('record.profile')->firstOrFail();
                    Gate::forUser($user)->authorize('recordMovement', $fresh);

                    return QuantityReturn::query()->where('obligation_id', $fresh->getKey())->whereKey($stored['return_id'])->firstOrFail();
                },
            );
        });
    }
}
