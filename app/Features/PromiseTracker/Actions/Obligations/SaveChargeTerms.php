<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\SaveChargeTermsData;
use App\Features\PromiseTracker\Domain\Charges\ChargeGuard;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\ChargeAccrualHistory;
use App\Features\PromiseTracker\Domain\Queries\ChargeTermsHash;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\ChargeProposalInvalidator;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class SaveChargeTerms
{
    public function __construct(
        private readonly ChargeTermsHash $chargeTermsHash,
        private readonly ChargeAccrualHistory $accrualHistory,
        private readonly ChargeGuard $chargeGuard,
        private readonly ActivityLogger $activityLogger,
        private readonly ChargeProposalInvalidator $proposalInvalidator,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, Obligation $obligation, SaveChargeTermsData $data): ObligationChargeTerm
    {
        $obligation->loadMissing('record.profile', 'moneySubject');
        Gate::forUser($user)->authorize('recordMovement', $obligation);

        return DB::transaction(function () use ($user, $obligation, $data): ObligationChargeTerm {
            $lockedObligation = $this->writeLock->obligation($obligation);
            $lockedObligation->loadMissing('record.profile', 'moneySubject');
            Gate::forUser($user)->authorize('recordMovement', $lockedObligation);

            if ($lockedObligation->subject_type !== SubjectType::Money || $lockedObligation->moneySubject === null) {
                throw ValidationException::withMessages(['chargeTerms' => 'Charges can only be set for a money promise.']);
            }
            if ($lockedObligation->kind === ObligationKind::Recurring) {
                throw ValidationException::withMessages(['chargeTerms' => 'Charges cannot be set on a recurring schedule. Set them on its generated occurrences.']);
            }

            $currency = StringNormalizer::uppercaseTrimmed($lockedObligation->moneySubject->currency);
            if ($currency !== StringNormalizer::uppercaseTrimmed($data->currency)) {
                throw ValidationException::withMessages(['currency' => 'Charge terms must use the promise currency.']);
            }

            $term = ObligationChargeTerm::query()
                ->whereKey($lockedObligation->getKey())
                ->lockForUpdate()
                ->first();
            $isExisting = $term instanceof ObligationChargeTerm;
            $storedTermsHash = $isExisting ? $term->terms_hash : null;
            $term ??= new ObligationChargeTerm(['obligation_id' => $lockedObligation->getKey()]);
            $lockedObligation->setRelation('chargeTerms', $term);
            $this->assertChargingModelUnmixed($lockedObligation, $term, $data->basis, $currency);

            $oldHash = $isExisting ? $this->chargeTermsHash->forObligation($lockedObligation) : null;
            $storedHashIsStale = $isExisting && $term->terms_hash !== $oldHash;
            $previous = [
                'mode' => $term->mode,
                'kind' => $term->kind,
                'basis' => $term->basis,
                'period' => $term->period,
                'rate' => $term->rate,
                'total_payable_minor' => $term->total_payable_minor,
                'allocation_order' => $term->allocation_order,
                'is_formal' => $term->is_formal,
            ];
            $previousTotal = $term->total_payable_minor === null ? null : (int) $term->total_payable_minor;
            $principalMinor = $this->principalTotal($lockedObligation, $currency);
            $upfrontTermsChanged = ! $isExisting
                || $storedHashIsStale
                || $previousTotal !== $data->totalPayableMinor;

            $term->forceFill([
                'mode' => $data->mode,
                'kind' => $data->kind,
                'rate' => $data->rate,
                'basis' => $data->basis,
                'period' => $data->period,
                'grace_days' => $data->graceDays,
                'cap_minor' => $data->capMinor,
                'total_payable_minor' => $data->totalPayableMinor,
                'penalty_kind' => $data->penaltyKind,
                'penalty_value' => $data->penaltyValue,
                'allocation_order' => $data->allocationOrder,
                'is_formal' => $data->isFormal,
            ]);

            if ($data->basis !== 'fixed_total' || ! $data->fixedTotalAgreedUpfront) {
                $term->forceFill([
                    'fixed_total_agreed_upfront_at' => null,
                    'fixed_total_agreed_upfront_by' => null,
                ]);
            } elseif ($upfrontTermsChanged || $term->fixed_total_agreed_upfront_at === null) {
                $term->forceFill([
                    'fixed_total_agreed_upfront_at' => now(),
                    'fixed_total_agreed_upfront_by' => $user->getKey(),
                ]);
            }

            $this->validateCompleteness($data, $principalMinor);
            $this->chargeGuard->assertTermsAllowed(
                $lockedObligation->record->profile,
                $data->kind,
                $data->basis,
                $data->penaltyKind,
                $term->fixed_total_agreed_upfront_at !== null,
            );

            $lockedObligation->setRelation('chargeTerms', $term);
            $newHash = $this->chargeTermsHash->forObligation($lockedObligation);
            $hashChanged = $oldHash === null || $oldHash !== $newHash;
            $shouldDowngradeAutoApply = $isExisting
                ? $hashChanged && ($previous['mode'] === 'auto_apply' || ! $data->isFormal)
                : ! $data->isFormal;
            if ($data->mode === 'auto_apply' && $shouldDowngradeAutoApply) {
                $term->forceFill(['mode' => 'auto_propose']);
                $newHash = $this->chargeTermsHash->forObligation($lockedObligation);
            }

            if ($isExisting && $storedTermsHash !== $newHash) {
                $term->forceFill(['last_charge_on' => null, 'next_charge_on' => null]);
                $this->proposalInvalidator->invalidateAll($lockedObligation, $user, 'Charge terms changed');
            }

            $term->forceFill(['terms_hash' => $newHash])->save();

            $this->activityLogger->record(
                $lockedObligation->record->profile,
                $user,
                $term,
                'charge_terms_saved',
                before: $isExisting ? $previous : null,
                after: [
                    'mode' => $term->mode,
                    'kind' => $term->kind,
                    'basis' => $term->basis,
                    'period' => $term->period,
                    'rate' => $term->rate,
                    'total_payable_minor' => $term->total_payable_minor,
                    'allocation_order' => $term->allocation_order,
                    'is_formal' => $term->is_formal,
                    'terms_hash' => $newHash,
                ],
            );

            return $term->refresh();
        });
    }

    private function assertChargingModelUnmixed(Obligation $obligation, ObligationChargeTerm $term, ?string $basis, string $currency): void
    {
        if ($basis === 'fixed_total') {
            if ($this->accrualHistory->confirmedThrough($obligation, $currency) !== null) {
                throw ValidationException::withMessages(['chargeTerms' => 'Accrued charges are already confirmed and cannot be replaced with fixed total terms.']);
            }

            return;
        }

        if (! in_array($basis, ['flat', 'reducing_simple'], true)) {
            return;
        }

        $fixedTotalPosted = $term->fixed_total_posted_at !== null
            || MoneyMovement::query()
                ->where('obligation_id', $obligation->getKey())
                ->where('currency', $currency)
                ->where('status', MovementStatus::Confirmed->value)
                ->where('entry', MoneyEntry::ProfitCharge->value)
                ->whereJsonContains('calculation', ['fixed_total' => true])
                ->exists();

        if ($fixedTotalPosted) {
            throw ValidationException::withMessages(['chargeTerms' => 'The fixed total is already posted and cannot be replaced with accrual terms.']);
        }
    }

    private function principalTotal(Obligation $obligation, string $currency): int
    {
        return Money::checkedMinor((string) MoneyMovement::query()
            ->where('obligation_id', $obligation->getKey())
            ->where('currency', $currency)
            ->where('status', MovementStatus::Confirmed->value)
            ->whereIn('entry', [MoneyEntry::OpeningBalance->value, MoneyEntry::Advance->value])
            ->sum('amount_minor'));
    }

    private function validateCompleteness(SaveChargeTermsData $data, int $principalMinor): void
    {
        if (! in_array($data->mode, ['auto_propose', 'auto_apply'], true)) {
            return;
        }

        if ($data->kind === 'none' || $data->basis === null || $data->period === null) {
            throw ValidationException::withMessages(['chargeTerms' => 'Automatic charges need a kind, basis, and period.']);
        }

        if ($data->basis === 'fixed_total') {
            if ($data->kind !== 'profit' || $data->totalPayableMinor === null) {
                throw ValidationException::withMessages(['totalPayable' => 'Fixed total terms need profit and a total payable amount.']);
            }

            if ($data->totalPayableMinor <= $principalMinor) {
                throw ValidationException::withMessages(['totalPayable' => 'Total payable must be greater than the original principal.']);
            }
            if ($data->capMinor !== null && $data->totalPayableMinor - $principalMinor > $data->capMinor) {
                throw ValidationException::withMessages(['cap' => __('charges.cap_exceeded')]);
            }
        } else {
            $rate = $data->rate;
            if ($rate === null || ! is_numeric($rate) || bccomp($rate, '0', 8) <= 0) {
                throw ValidationException::withMessages(['rate' => 'Automatic accrual needs a rate greater than zero.']);
            }
        }

        if ($data->penaltyKind !== 'none' && $data->penaltyValue === null) {
            throw ValidationException::withMessages(['penaltyValue' => 'Automatic penalties need a value.']);
        }
    }
}
