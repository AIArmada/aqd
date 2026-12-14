<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Money;

use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\ChargeProposalInvalidator;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use App\Features\PromiseTracker\Persistence\SubmissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class DismissProposedMovement
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RecordWriteLock $writeLock, private readonly SubmissionKeys $submissions) {}

    public function handle(User $user, MoneyMovement $movement, ?string $submissionKey = null): MoneyMovement
    {
        $movement->loadMissing('obligation.record.profile');
        Gate::forUser($user)->authorize('recordMovement', $movement->obligation);

        return DB::transaction(function () use ($user, $movement, $submissionKey): MoneyMovement {
            return $this->submissions->run(
                $user,
                $movement->obligation->record->profile,
                'money.dismiss',
                $submissionKey,
                ['movement_id' => (string) $movement->getKey()],
                function () use ($user, $movement): MoneyMovement {
                    $lockedObligation = $this->writeLock->obligation($movement->obligation);
                    $lockedObligation->loadMissing('record.profile');
                    Gate::forUser($user)->authorize('recordMovement', $lockedObligation);

                    $lockedMovement = MoneyMovement::query()
                        ->whereKey($movement->getKey())
                        ->where('obligation_id', $lockedObligation->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();
                    if ($lockedMovement->status !== MovementStatus::Proposed) {
                        throw ValidationException::withMessages(['movement' => 'Only proposed movements can be dismissed.']);
                    }

                    $beforeStatus = $lockedObligation->status;
                    $lockedMovement->forceFill([
                        'status' => MovementStatus::Voided,
                        'void_reason' => ChargeProposalInvalidator::DISMISSED_REASON,
                    ])->save();
                    $this->activityLogger->record(
                        $lockedObligation->record->profile,
                        $user,
                        $lockedMovement,
                        'proposed_movement_dismissed',
                        before: ['status' => MovementStatus::Proposed->value, 'obligation_status' => $beforeStatus->value],
                        after: [
                            'status' => MovementStatus::Voided->value,
                            'reason' => ChargeProposalInvalidator::DISMISSED_REASON,
                            'obligation_status' => $beforeStatus->value,
                        ],
                    );

                    return $lockedMovement->refresh();
                },
                fn (MoneyMovement $dismissed): array => ['movement_id' => (string) $dismissed->getKey()],
                function (array $stored) use ($user, $movement): MoneyMovement {
                    $fresh = Obligation::query()->whereKey($movement->obligation_id)->with('record.profile')->firstOrFail();
                    Gate::forUser($user)->authorize('recordMovement', $fresh);

                    return MoneyMovement::query()->where('obligation_id', $fresh->getKey())->whereKey($stored['movement_id'])->firstOrFail();
                },
            );
        });
    }
}
