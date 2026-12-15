<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Charges\ChargeEligibility;
use App\Features\PromiseTracker\Domain\Charges\ChargeGuard;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Domain\Obligations\ObligationStatusMachine;
use App\Features\PromiseTracker\Domain\Queries\BankReferenceDuplicate;
use App\Features\PromiseTracker\Domain\Queries\ChargeBudget;
use App\Features\PromiseTracker\Domain\Queries\ChargeTermsHash;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Validation\ValidationException;

final readonly class MovementConfirmation
{
    public function __construct(
        private OutstandingBalance $outstandingBalance,
        private ObligationStatusMachine $statusMachine,
        private ActivityLogger $activityLogger,
        private InstalmentAllocator $instalmentAllocator,
        private ChargeTermsHash $chargeTermsHash,
        private ChargeBudget $chargeBudget,
        private ChargeGuard $chargeGuard,
        private ChargeEligibility $eligibility,
        private BankReferenceDuplicate $bankReferenceDuplicate,
    ) {}

    public function confirm(
        MoneyMovement $movement,
        ?User $actor,
        string $activityAction = 'proposed_movement_confirmed',
    ): MoneyMovement {
        $movement->loadMissing('obligation.record.profile', 'obligation.moneySubject');
        $obligation = $movement->obligation;
        $this->outstandingBalance->forget($obligation);
        $beforeBalances = $this->outstandingBalance->forObligation($obligation);
        $this->assertSubjectCurrency($movement, $beforeBalances[$movement->currency] ?? 0);
        $this->assertChargeTermsAreCurrent($movement, $beforeBalances[$movement->currency] ?? 0);

        $updates = ['status' => MovementStatus::Confirmed];
        if ($movement->verification_level === VerificationLevel::Reported) {
            $updates['verification_level'] = VerificationLevel::MutuallyConfirmed;
        }
        $movement->forceFill($updates)->save();
        $this->instalmentAllocator->allocateConfirmedReduction(
            $movement,
            $beforeBalances[$movement->currency] ?? 0,
        );
        $fixedTotalPosted = $this->stampFixedTotal($movement);

        $this->outstandingBalance->forget($obligation);
        $afterBalances = $this->outstandingBalance->forObligation($obligation);
        $previousStatus = $obligation->status;
        $nextStatus = $this->statusMachine->afterConfirmedMovement($previousStatus, $afterBalances);
        $closureReason = $nextStatus === ObligationStatus::Settled
            ? $this->statusMachine->closureReasonForMovement($movement->entry) ?? $obligation->closure_reason
            : null;
        $obligation->forceFill([
            'status' => $nextStatus,
            'closure_reason' => $closureReason,
        ])->save();

        $this->activityLogger->record(
            $obligation->record->profile,
            $actor,
            $movement,
            $activityAction,
            before: [
                'status' => MovementStatus::Proposed->value,
                'obligation_status' => $previousStatus->value,
                'balances' => $beforeBalances,
            ],
            after: [
                'status' => MovementStatus::Confirmed->value,
                'obligation_status' => $obligation->status->value,
                'balances' => $afterBalances,
                'fixed_total_posted' => $fixedTotalPosted,
            ],
        );

        return $movement->refresh();
    }

    private function assertSubjectCurrency(MoneyMovement $movement, int $balance): void
    {
        $obligation = $movement->obligation;
        if ($obligation->subject_type === SubjectType::Money) {
            $subjectCurrency = $obligation->moneySubject?->currency;
            if ($subjectCurrency === null || strtoupper($movement->currency) !== strtoupper($subjectCurrency)) {
                throw ValidationException::withMessages(['movement' => 'Movements must use the currency of this promise.']);
            }
        }

        if (is_string($movement->source_reference) && trim($movement->source_reference) !== '') {
            $importRowId = $movement->calculation['import_row_id'] ?? null;
            if ($this->bankReferenceDuplicate->exists(
                (string) $obligation->record->profile_id,
                $movement->source_reference,
                (int) $movement->amount_minor,
                $movement->currency,
                $movement->occurred_on->toDateString(),
                excludeMovementId: (string) $movement->getKey(),
                excludeImportRowId: is_string($importRowId) ? $importRowId : null,
            )) {
                throw ValidationException::withMessages(['movement' => 'A confirmed movement with this bank reference, amount and date already exists in this workspace.']);
            }
        }

        if (($movement->calculation['allow_overpayment'] ?? false) === true) {
            return;
        }

        if (! $this->reducesBalance($movement->entry, $obligation->direction, $balance)) {
            return;
        }

        if ((int) $movement->amount_minor > abs($balance)) {
            throw ValidationException::withMessages(['movement' => 'The amount cannot exceed the outstanding balance. Record an explicit overpayment or refund only when the excess is intended.']);
        }
    }

    private function reducesBalance(MoneyEntry $entry, Direction $direction, int $currentBalance): bool
    {
        if (in_array($entry, [MoneyEntry::Forgiveness, MoneyEntry::WriteOff, MoneyEntry::Offset], true)) {
            return true;
        }

        if (! in_array($entry, [MoneyEntry::Payment, MoneyEntry::Collection, MoneyEntry::AdjustmentDown], true)) {
            return false;
        }

        if ($currentBalance === 0) {
            return true;
        }

        $signedEffect = $entry->signedEffectForBalance($direction, $currentBalance);

        return $currentBalance > 0 ? $signedEffect < 0 : $signedEffect > 0;
    }

    private function assertChargeTermsAreCurrent(MoneyMovement $movement, int $balance): void
    {
        if (! $movement->entry->isCharge() && $movement->entry !== MoneyEntry::Charge) {
            return;
        }

        if (! $this->eligibility->allows($movement->obligation, $balance)) {
            throw ValidationException::withMessages(['movement' => 'Charges require an active open promise with an outstanding balance in the original direction.']);
        }

        $terms = ObligationChargeTerm::query()
            ->whereKey($movement->obligation_id)
            ->lockForUpdate()
            ->first();
        $profile = $movement->obligation->record->profile;
        $this->chargeGuard->assertManualEntryAllowed($profile, $movement->entry, $terms);
        if ($profile->interest_free_mode && $movement->entry === MoneyEntry::Penalty
            && ($movement->calculation['penalty_kind'] ?? null) === 'percent_of_overdue') {
            throw ValidationException::withMessages(['movement' => __('charges.guard.percentage_penalty_blocked')]);
        }

        $isFixedTotal = (bool) ($movement->calculation['fixed_total'] ?? false);
        $movementTermsHash = $movement->calculation['terms_hash'] ?? null;

        if (! $terms instanceof ObligationChargeTerm) {
            if (is_string($movementTermsHash) || $isFixedTotal) {
                throw ValidationException::withMessages(['movement' => 'The charge terms are no longer available.']);
            }

            return;
        }

        $obligation = $movement->obligation;
        $obligation->setRelation('chargeTerms', $terms);
        $currentTermsHash = $this->chargeTermsHash->forObligation($obligation);
        $this->chargeBudget->assertAvailable($obligation, $terms, $movement->currency, $movement->amount_minor, (string) $movement->getKey());

        if (is_string($movementTermsHash)) {
            $this->chargeGuard->assertTermsAllowed(
                $profile,
                $terms->kind,
                $terms->basis,
                $terms->penalty_kind,
                $terms->fixed_total_agreed_upfront_at !== null,
            );
        }

        if (is_string($movementTermsHash) && ! hash_equals($currentTermsHash, $movementTermsHash)) {
            throw ValidationException::withMessages(['movement' => 'The charge proposal uses outdated terms.']);
        }

        if ($movement->entry === MoneyEntry::Penalty && is_string($movementTermsHash)
            && ! $this->eligibility->penaltyIsCurrent($obligation, $terms, $movement, $balance, $currentTermsHash)) {
            throw ValidationException::withMessages(['movement' => 'The overdue penalty calculation is outdated.']);
        }

        if ($isFixedTotal && ! $this->chargeTermsHash->isAttested($terms, $currentTermsHash)) {
            throw ValidationException::withMessages(['movement' => 'Attest to the current documented fixed total terms before confirmation.']);
        }
    }

    private function stampFixedTotal(MoneyMovement $movement): bool
    {
        if (! (bool) ($movement->calculation['fixed_total'] ?? false)) {
            return false;
        }

        $terms = ObligationChargeTerm::query()
            ->whereKey($movement->obligation_id)
            ->lockForUpdate()
            ->first();
        if (! $terms instanceof ObligationChargeTerm) {
            throw ValidationException::withMessages(['movement' => 'The fixed total terms are no longer available.']);
        }

        if ($terms->fixed_total_posted_at !== null) {
            throw ValidationException::withMessages(['movement' => 'The fixed total has already been posted.']);
        }

        $terms->forceFill(['fixed_total_posted_at' => now()])->save();

        return true;
    }
}
