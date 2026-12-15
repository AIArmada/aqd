<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Actions\Data\OffsetObligationsData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Domain\Charges\ChargeGuard;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Domain\Obligations\ObligationStatusMachine;
use App\Features\PromiseTracker\Domain\Queries\BankReferenceDuplicate;
use App\Features\PromiseTracker\Domain\Queries\ChargeBudget;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationShare;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\RecordParty;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class ConfirmedMovementWriter
{
    public function __construct(
        private OutstandingBalance $outstandingBalance,
        private ObligationStatusMachine $statusMachine,
        private ActivityLogger $activityLogger,
        private ChargeGuard $chargeGuard,
        private ChargeBudget $chargeBudget,
        private ChargePrincipalChange $chargePrincipalChange,
        private InstalmentAllocator $instalmentAllocator,
        private RecordWriteLock $writeLock,
        private SubmissionKeys $submissions,
        private BankReferenceDuplicate $bankReferenceDuplicate,
    ) {}

    public function handle(User $user, Obligation $obligation, RecordMovementData $data): MoneyMovement
    {
        if ($data->entry === MoneyEntry::Offset) {
            throw ValidationException::withMessages(['movement' => 'Use the paired offset workflow to record an agreed offset.']);
        }
        if ($obligation->kind === ObligationKind::Recurring) {
            throw ValidationException::withMessages(['movement' => 'A recurring schedule carries no balance itself. Record movements on its generated occurrences.']);
        }

        return $this->write($user, $obligation, $data);
    }

    /**
     * Scheduler opening for a generated recurrence occurrence. Narrowly
     * authorized: scheduler-marked opening balances on occurrence children
     * only, recorded with no user actor instead of an impersonated owner.
     */
    public function handleSystem(Obligation $obligation, RecordMovementData $data): MoneyMovement
    {
        if ($data->entry !== MoneyEntry::OpeningBalance
            || $data->attributedPartyId !== null
            || $data->sourceReference !== null
            || ($data->calculation['materialized_by'] ?? null) !== 'scheduler'
            || $obligation->parent_obligation_id === null) {
            throw new LogicException('System movement writes are limited to scheduler-marked recurrence occurrence openings.');
        }

        return $this->write(null, $obligation, $data);
    }

    /** @return array{payable: MoneyMovement, receivable: MoneyMovement} */
    public function offset(User $user, OffsetObligationsData $data, ?string $submissionKey = null): array
    {
        $this->requireTransaction();

        $ids = [$data->payableObligationId, $data->receivableObligationId];
        $recordIds = Obligation::query()->whereIn('id', $ids)->pluck('record_id')->map(static fn (mixed $id): string => (string) $id)->unique()->values()->all();
        $this->writeLock->records(array_values($recordIds));
        $locked = Obligation::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->with(['record.profile', 'moneySubject'])
            ->get()
            ->keyBy(fn (Obligation $obligation): string => (string) $obligation->getKey());
        $payable = $locked->get($data->payableObligationId);
        $receivable = $locked->get($data->receivableObligationId);

        if (! $payable instanceof Obligation || ! $receivable instanceof Obligation) {
            throw ValidationException::withMessages(['obligations' => 'Choose two available promises.']);
        }

        Gate::forUser($user)->authorize('recordMovement', $payable);
        Gate::forUser($user)->authorize('recordMovement', $receivable);

        if ($payable->record->profile_id !== $receivable->record->profile_id
            || $payable->record->is_archived
            || $receivable->record->is_archived
            || $payable->shares()->exists()
            || $receivable->shares()->exists()
            || $payable->subject_type !== SubjectType::Money
            || $receivable->subject_type !== SubjectType::Money
            || $payable->moneySubject?->currency !== $data->currency
            || $receivable->moneySubject?->currency !== $data->currency) {
            throw ValidationException::withMessages(['obligations' => 'Offsets require unarchived, unsplit money promises in the same profile and currency.']);
        }
        foreach ([$payable, $receivable] as $leg) {
            if ($leg->kind === ObligationKind::Recurring || ! $leg->isActive()) {
                throw ValidationException::withMessages(['obligations' => 'Offsets require active promises. Activate conditional promises before offsetting them.']);
            }
        }

        $payablePartyId = $this->primaryCounterpartyId($payable);
        $receivablePartyId = $this->primaryCounterpartyId($receivable);
        if ($payablePartyId === null || $payablePartyId !== $receivablePartyId) {
            throw ValidationException::withMessages(['obligations' => 'Offsets must be between promises with the same primary party.']);
        }

        return $this->submissions->run(
            $user,
            $payable->record->profile,
            'money.offset',
            $submissionKey,
            [
                'payable_obligation_id' => (string) $payable->getKey(),
                'receivable_obligation_id' => (string) $receivable->getKey(),
                'amount_minor' => $data->amountMinor,
                'currency' => $data->currency,
                'occurred_on' => $data->occurredOn,
            ],
            /** @return array{payable: MoneyMovement, receivable: MoneyMovement} */
            function () use ($user, $payable, $receivable, $data): array {
                $this->outstandingBalance->forget($payable);
                $this->outstandingBalance->forget($receivable);
                $payableBalance = $this->outstandingBalance->forObligation($payable)[$data->currency] ?? 0;
                $receivableBalance = $this->outstandingBalance->forObligation($receivable)[$data->currency] ?? 0;
                if ($payable->status !== ObligationStatus::Open || $receivable->status !== ObligationStatus::Open
                    || $payableBalance === 0 || $receivableBalance === 0
                    || $payable->direction->forBalance($payableBalance) !== Direction::Payable
                    || $receivable->direction->forBalance($receivableBalance) !== Direction::Receivable) {
                    throw ValidationException::withMessages(['obligations' => 'Offsets require open promises with opposite current balance directions.']);
                }

                if ($data->amountMinor > min(abs($payableBalance), abs($receivableBalance))) {
                    throw ValidationException::withMessages(['amount' => 'The offset cannot exceed either outstanding balance.']);
                }

                if ($data->occurredOn > today($payable->record->profile->timezone)->toDateString()) {
                    throw ValidationException::withMessages(['occurredOn' => 'An offset cannot be recorded in the future.']);
                }

                $agreementCalculation = [
                    'counterparty_agreement_attested' => $data->agreementAttested,
                    'agreement_source' => $data->agreementProposalId !== null ? 'alternate_settlement_proposal' : 'direct_offset',
                    'agreement_proposal_id' => $data->agreementProposalId,
                ];
                $payableMovement = $this->write(
                    $user,
                    $payable,
                    RecordMovementData::confirmed(
                        $data->amountMinor,
                        $data->currency,
                        MoneyEntry::Offset,
                        $data->occurredOn,
                        calculation: $agreementCalculation,
                        activityAction: 'offset_applied',
                    ),
                );
                $receivableMovement = $this->write(
                    $user,
                    $receivable,
                    RecordMovementData::confirmed(
                        $data->amountMinor,
                        $data->currency,
                        MoneyEntry::Offset,
                        $data->occurredOn,
                        calculation: $agreementCalculation,
                        activityAction: 'offset_applied',
                    ),
                );

                $payableMovement->forceFill(['linked_movement_id' => $receivableMovement->getKey()])->save();
                $receivableMovement->forceFill(['linked_movement_id' => $payableMovement->getKey()])->save();

                return ['payable' => $payableMovement->refresh(), 'receivable' => $receivableMovement->refresh()];
            },
            /** @param array{payable: MoneyMovement, receivable: MoneyMovement} $movements */
            fn (array $movements): array => [
                'payable_id' => (string) $movements['payable']->getKey(),
                'receivable_id' => (string) $movements['receivable']->getKey(),
            ],
            /** @return array{payable: MoneyMovement, receivable: MoneyMovement} */
            function (array $stored) use ($user, $payable, $receivable): array {
                $freshPayable = Obligation::query()->whereKey($payable->getKey())->with('record.profile')->firstOrFail();
                $freshReceivable = Obligation::query()->whereKey($receivable->getKey())->with('record.profile')->firstOrFail();
                Gate::forUser($user)->authorize('recordMovement', $freshPayable);
                Gate::forUser($user)->authorize('recordMovement', $freshReceivable);

                return [
                    'payable' => MoneyMovement::query()->where('obligation_id', $freshPayable->getKey())->whereKey($stored['payable_id'])->firstOrFail(),
                    'receivable' => MoneyMovement::query()->where('obligation_id', $freshReceivable->getKey())->whereKey($stored['receivable_id'])->firstOrFail(),
                ];
            },
        );
    }

    private function attributedPartyId(Obligation $obligation, RecordMovementData $data, MoneyEntry $entry): ?string
    {
        if ($data->attributedPartyId === null) {
            return null;
        }

        if (! $entry->isSettlement()) {
            throw ValidationException::withMessages(['partyId' => 'Only a payment or collection can be attributed to a person.']);
        }

        $partyId = strtolower($data->attributedPartyId);
        if (! Str::isUuid($partyId)) {
            throw ValidationException::withMessages(['partyId' => 'Choose a valid person.']);
        }

        $profileId = (string) $obligation->record->profile_id;
        $partyExists = Party::query()
            ->whereKey($partyId)
            ->where('profile_id', $profileId)
            ->where('status', PartyStatus::Active->value)
            ->exists();
        if (! $partyExists) {
            throw ValidationException::withMessages(['partyId' => 'Choose a valid person.']);
        }

        $involved = ObligationShare::query()
            ->where('obligation_id', $obligation->getKey())
            ->where('party_id', $partyId)
            ->exists()
            || RecordParty::query()
                ->where('record_id', $obligation->record_id)
                ->where('party_id', $partyId)
                ->where('role', PartyRole::Counterparty->value)
                ->exists();
        if (! $involved) {
            throw ValidationException::withMessages(['partyId' => 'Payments can only be attributed to someone on this promise.']);
        }

        return $partyId;
    }

    private function primaryCounterpartyId(Obligation $obligation): ?string
    {
        return RecordParty::query()
            ->where('record_id', $obligation->record_id)
            ->where('role', PartyRole::Counterparty->value)
            ->where('is_primary', true)
            ->value('party_id');
    }

    private function write(?User $user, Obligation $obligation, RecordMovementData $data): MoneyMovement
    {
        $obligation->loadMissing('record.profile', 'moneySubject', 'chargeTerms');
        if ($user !== null) {
            Gate::forUser($user)->authorize('recordMovement', $obligation);
        }

        $this->requireTransaction();

        $lockedObligation = $this->writeLock->obligation($obligation);
        $lockedObligation->loadMissing('record.profile', 'moneySubject', 'chargeTerms');
        if ($user !== null) {
            Gate::forUser($user)->authorize('recordMovement', $lockedObligation);
        }

        if ($lockedObligation->record->is_archived) {
            throw ValidationException::withMessages(['movement' => __('promises.restore_before_recording')]);
        }

        if ($data->occurredOn > today($lockedObligation->record->profile->timezone)->toDateString()) {
            throw ValidationException::withMessages(['occurredOn' => __('promises.history_date_future')]);
        }

        if ($lockedObligation->subject_type !== SubjectType::Money) {
            throw ValidationException::withMessages(['movement' => 'Only money promises can record money movements.']);
        }

        if ($data->amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive amount.']);
        }

        $currency = StringNormalizer::uppercase($data->currency);
        $subjectCurrency = $lockedObligation->moneySubject === null ? null : StringNormalizer::uppercase($lockedObligation->moneySubject->currency);
        if ($subjectCurrency === null || $currency !== $subjectCurrency) {
            throw ValidationException::withMessages(['currency' => 'Movements must use the currency of this promise.']);
        }

        $this->outstandingBalance->forget($lockedObligation);
        $balances = $this->outstandingBalance->forObligation($lockedObligation);
        $currentBalance = $balances[$currency] ?? 0;
        $entry = $data->entry ?? MoneyEntry::settlementFor($lockedObligation->direction, $currentBalance);
        $amountMinor = $data->amountMinor;

        if ($entry->isCharge() || $entry === MoneyEntry::Charge) {
            $this->chargeGuard->assertManualEntryAllowed(
                $lockedObligation->record->profile,
                $entry,
                $lockedObligation->chargeTerms,
            );
            $this->chargeBudget->assertAvailable($lockedObligation, $lockedObligation->chargeTerms, $currency, $amountMinor);
        }

        if (in_array($entry, [MoneyEntry::Forgiveness, MoneyEntry::WriteOff, MoneyEntry::Offset], true)
            && $amountMinor > abs($currentBalance)) {
            throw ValidationException::withMessages(['amount' => 'The amount cannot exceed the outstanding balance.']);
        }

        $reducesBalance = $this->reducesBalance($entry, $lockedObligation->direction, $currentBalance);
        if ($reducesBalance && $amountMinor > abs($currentBalance) && ! $data->allowOverpayment) {
            throw ValidationException::withMessages(['amount' => 'The amount cannot exceed the outstanding balance. Record an explicit overpayment or refund only when the excess is intended.']);
        }

        $calculation = $data->calculation;
        if (in_array($entry, [MoneyEntry::Forgiveness, MoneyEntry::WriteOff, MoneyEntry::Offset], true)) {
            $calculation = array_merge($calculation ?? [], [
                'signed_effect' => $entry->signedEffectForBalance($lockedObligation->direction, $currentBalance),
            ]);
        }
        if ($data->allowOverpayment && $reducesBalance && $amountMinor > abs($currentBalance)) {
            $calculation = array_merge($calculation ?? [], ['allow_overpayment' => true]);
        }

        $sourceReference = $data->sourceReference !== null ? trim($data->sourceReference) : null;
        if ($sourceReference !== null && $sourceReference !== '') {
            $importRowId = $calculation['import_row_id'] ?? null;
            if ($this->bankReferenceDuplicate->exists(
                (string) $lockedObligation->record->profile_id,
                $sourceReference,
                $amountMinor,
                $currency,
                $data->occurredOn,
                excludeImportRowId: is_string($importRowId) ? $importRowId : null,
            )) {
                throw ValidationException::withMessages(['sourceReference' => 'A confirmed movement with this bank reference, amount and date already exists in this workspace.']);
            }
        }

        $verificationLevel = VerificationLevel::tryFrom(is_string($calculation['verification_level'] ?? null) ? $calculation['verification_level'] : '') ?? VerificationLevel::Unverified;
        if ($verificationLevel === VerificationLevel::ExternalVerified) {
            $verificationLevel = VerificationLevel::Unverified;
        }

        $movement = $lockedObligation->moneyMovements()->create([
            'entry' => $entry,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'occurred_on' => $data->occurredOn,
            'status' => MovementStatus::Confirmed,
            'verification_level' => $verificationLevel,
            'source_reference' => $data->sourceReference,
            'note' => $data->note,
            'calculation' => $calculation,
            'recorded_by' => $user?->getKey(),
            'party_id' => $this->attributedPartyId($lockedObligation, $data, $entry),
        ]);

        $this->instalmentAllocator->allocateConfirmedReduction($movement, $currentBalance);

        if (in_array($entry, [MoneyEntry::OpeningBalance, MoneyEntry::Advance], true)) {
            $this->chargePrincipalChange->handle($lockedObligation, $user);
        }

        $this->outstandingBalance->forget($lockedObligation);
        $updatedBalances = $this->outstandingBalance->forObligation($lockedObligation);
        $previousStatus = $lockedObligation->status;
        $nextStatus = $this->statusMachine->afterConfirmedMovement($previousStatus, $updatedBalances);
        $closureReason = $nextStatus === ObligationStatus::Settled
            ? $this->statusMachine->closureReasonForMovement($entry) ?? $lockedObligation->closure_reason
            : null;
        $lockedObligation->forceFill([
            'status' => $nextStatus,
            'closure_reason' => $closureReason,
        ])->save();

        $this->activityLogger->record(
            $lockedObligation->record->profile,
            $user,
            $movement,
            $data->activityAction,
            before: ['obligation_status' => $previousStatus->value, 'balances' => $balances],
            after: [
                'entry' => $entry->value,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'obligation_status' => $lockedObligation->status->value,
                'balances' => $updatedBalances,
            ],
        );

        return $movement;
    }

    private function reducesBalance(MoneyEntry $entry, Direction $direction, int $currentBalance): bool
    {
        if (! in_array($entry, [MoneyEntry::Payment, MoneyEntry::Collection, MoneyEntry::AdjustmentDown], true)) {
            return false;
        }

        if ($currentBalance === 0) {
            return true;
        }

        $signedEffect = $entry->signedEffectForBalance($direction, $currentBalance);

        return $currentBalance > 0 ? $signedEffect < 0 : $signedEffect > 0;
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Confirmed movement writes require an owning action transaction.');
        }
    }
}
