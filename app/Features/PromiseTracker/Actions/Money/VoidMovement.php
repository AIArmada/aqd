<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Money;

use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Domain\Enums\ClosureReason;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Obligations\ObligationStatusMachine;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\ChargePrincipalChange;
use App\Features\PromiseTracker\Persistence\InstalmentAllocator;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use App\Features\PromiseTracker\Persistence\SubmissionKeys;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class VoidMovement
{
    public function __construct(
        private readonly OutstandingBalance $outstandingBalance,
        private readonly ObligationStatusMachine $statusMachine,
        private readonly ActivityLogger $activityLogger,
        private readonly ChargePrincipalChange $chargePrincipalChange,
        private readonly InstalmentAllocator $instalmentAllocator,
        private readonly RecordWriteLock $writeLock,
        private readonly SubmissionKeys $submissions,
    ) {}

    public function handle(User $user, MoneyMovement $movement, VoidMovementData $data, ?string $submissionKey = null): MoneyMovement
    {
        $movement->loadMissing('obligation.record.profile');
        Gate::forUser($user)->authorize('recordMovement', $movement->obligation);

        return DB::transaction(function () use ($user, $movement, $data, $submissionKey): MoneyMovement {
            return $this->submissions->run(
                $user,
                $movement->obligation->record->profile,
                'money.void',
                $submissionKey,
                [
                    'movement_id' => (string) $movement->getKey(),
                    'reason' => $data->reason,
                ],
                function () use ($user, $movement, $data): MoneyMovement {
                    $initial = MoneyMovement::query()->whereKey($movement->getKey())->firstOrFail();
                    $linkedId = $initial->linked_movement_id;
                    $reverseLinkedIds = MoneyMovement::query()
                        ->where('linked_movement_id', $initial->getKey())
                        ->pluck('id');
                    $movementIds = collect([$initial->getKey(), $linkedId])->merge($reverseLinkedIds)
                        ->filter()
                        ->unique()
                        ->sort()
                        ->values();
                    $obligationIds = MoneyMovement::query()->whereIn('id', $movementIds)->pluck('obligation_id')->unique()->sort()->values();
                    $recordIds = Obligation::query()->whereIn('id', $obligationIds)->pluck('record_id')->unique()->sort()->values();
                    $this->writeLock->records(array_values($recordIds->map(static fn (mixed $id): string => (string) $id)->all()));
                    $lockedObligations = Obligation::query()
                        ->whereKey($obligationIds->all())
                        ->with('record.profile')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                    foreach ($lockedObligations as $obligation) {
                        Gate::forUser($user)->authorize('recordMovement', $obligation);
                        if ($obligation->record->is_archived) {
                            throw ValidationException::withMessages(['movement' => __('promises.restore_before_recording')]);
                        }
                    }

                    $lockedMovements = MoneyMovement::query()
                        ->whereIn('id', $movementIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                    $lockedMovements->load('obligation.record.profile');
                    $lockedMovement = $lockedMovements->firstWhere('id', $initial->getKey());

                    if (! $lockedMovement instanceof MoneyMovement) {
                        throw ValidationException::withMessages(['movement' => 'This movement is no longer available.']);
                    }

                    if ($lockedMovements->count() !== $movementIds->count() || $lockedObligations->count() !== $obligationIds->count()) {
                        throw ValidationException::withMessages(['movement' => 'The linked movement history has changed.']);
                    }

                    foreach ($lockedMovements as $candidate) {
                        $obligation = $lockedObligations->firstWhere('id', $candidate->obligation_id);
                        if (! $obligation instanceof Obligation) {
                            throw ValidationException::withMessages(['movement' => 'The linked movement history has changed.']);
                        }
                        Gate::forUser($user)->authorize('recordMovement', $obligation);
                    }
                    $this->assertValidLinkage($lockedMovement, $lockedMovements);

                    if ($lockedMovements->contains(fn (MoneyMovement $candidate): bool => $candidate->status === MovementStatus::Proposed)) {
                        throw ValidationException::withMessages(['movement' => 'Proposed movements must be dismissed, not voided.']);
                    }

                    if ($lockedMovements->contains(fn (MoneyMovement $candidate): bool => $candidate->status !== MovementStatus::Confirmed)) {
                        throw ValidationException::withMessages(['movement' => 'Only confirmed movements can be voided.']);
                    }

                    $beforeBalances = [];

                    foreach ($lockedObligations as $obligation) {
                        $this->outstandingBalance->forget($obligation);
                        $beforeBalances[$obligation->getKey()] = $this->outstandingBalance->forObligation($obligation);
                    }

                    foreach ($lockedMovements as $candidate) {
                        $this->instalmentAllocator->reverseMovementAllocations($candidate);
                        $candidate->forceFill([
                            'status' => MovementStatus::Voided,
                            'void_reason' => $data->reason,
                        ])->save();
                    }

                    foreach ($lockedObligations as $obligation) {
                        if ($lockedMovements->contains(fn (MoneyMovement $candidate): bool => $candidate->obligation_id === $obligation->getKey()
                            && in_array($candidate->entry, [MoneyEntry::OpeningBalance, MoneyEntry::Advance], true))) {
                            $this->chargePrincipalChange->handle($obligation, $user);
                        }

                        $this->outstandingBalance->forget($obligation);
                        $after = $this->outstandingBalance->forObligation($obligation);
                        $status = $this->statusMachine->afterConfirmedMovement($obligation->status, $after);
                        $closureReason = $this->closureReasonAfterVoid($obligation, $status);
                        $obligation->forceFill(['status' => $status, 'closure_reason' => $closureReason])->save();
                    }

                    foreach ($lockedMovements as $candidate) {
                        $obligation = $lockedObligations->firstWhere('id', $candidate->obligation_id);
                        if (! $obligation instanceof Obligation) {
                            throw new \LogicException('The locked movement has no locked obligation.');
                        }
                        $this->activityLogger->record(
                            $obligation->record->profile,
                            $user,
                            $candidate,
                            'money_movement_voided',
                            before: ['status' => MovementStatus::Confirmed->value, 'balances' => $beforeBalances[$obligation->getKey()]],
                            after: [
                                'status' => MovementStatus::Voided->value,
                                'reason' => $data->reason,
                                'paired_movement_id' => $lockedMovements->count() > 1 ? $lockedMovements->firstWhere('id', '!=', $candidate->getKey())?->getKey() : null,
                                'balances' => $this->outstandingBalance->forObligation($obligation),
                            ],
                        );
                    }

                    return $lockedMovement->refresh();
                },
                fn (MoneyMovement $voided): array => ['movement_id' => (string) $voided->getKey()],
                function (array $stored) use ($user, $movement): MoneyMovement {
                    $fresh = Obligation::query()->whereKey($movement->obligation_id)->with('record.profile')->firstOrFail();
                    Gate::forUser($user)->authorize('recordMovement', $fresh);

                    return MoneyMovement::query()->where('obligation_id', $fresh->getKey())->whereKey($stored['movement_id'])->firstOrFail();
                },
            );
        });
    }

    /** @param Collection<int, MoneyMovement> $movements */
    private function assertValidLinkage(MoneyMovement $movement, Collection $movements): void
    {
        $reverse = MoneyMovement::query()->where('linked_movement_id', $movement->getKey())->pluck('id');
        if ($movement->entry !== MoneyEntry::Offset) {
            if ($movements->count() === 1 && $movement->linked_movement_id === null && $reverse->isEmpty()) {
                return;
            }
            throw ValidationException::withMessages(['movement' => 'Non-offset movements cannot have linked settlement history.']);
        }

        $pair = $movements->firstWhere('id', $movement->linked_movement_id);
        if ($movements->count() !== 2
            || ! $pair instanceof MoneyMovement
            || $pair->is($movement)
            || $pair->entry !== MoneyEntry::Offset
            || $pair->linked_movement_id !== $movement->getKey()
            || $reverse->all() !== [$pair->getKey()]
            || MoneyMovement::query()->where('linked_movement_id', $pair->getKey())->pluck('id')->all() !== [$movement->getKey()]
            || $pair->obligation_id === $movement->obligation_id
            || $pair->obligation->record->profile_id !== $movement->obligation->record->profile_id
            || $pair->amount_minor !== $movement->amount_minor
            || $pair->currency !== $movement->currency
            || $pair->occurred_on->toDateString() !== $movement->occurred_on->toDateString()
            || ($movement->calculation['counterparty_agreement_attested'] ?? false) !== true
            || ($pair->calculation['counterparty_agreement_attested'] ?? false) !== true) {
            throw ValidationException::withMessages(['movement' => 'The offset pair is incomplete or inconsistent. No movement was voided.']);
        }
    }

    private function closureReasonAfterVoid(Obligation $obligation, ObligationStatus $status): ?ClosureReason
    {
        if ($status !== ObligationStatus::Settled) {
            return null;
        }

        if ($obligation->closure_reason !== null) {
            return $obligation->closure_reason;
        }

        $movement = $obligation->moneyMovements()
            ->where('status', MovementStatus::Confirmed->value)
            ->whereIn('entry', [
                MoneyEntry::Payment->value,
                MoneyEntry::Collection->value,
                MoneyEntry::Forgiveness->value,
                MoneyEntry::WriteOff->value,
                MoneyEntry::Offset->value,
            ])
            ->latest('occurred_on')
            ->latest('created_at')
            ->first();

        return $movement === null ? null : $this->statusMachine->closureReasonForMovement($movement->entry);
    }
}
