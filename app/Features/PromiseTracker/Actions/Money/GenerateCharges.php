<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Money;

use App\Features\PromiseTracker\Domain\Charges\ChargeAnniversary;
use App\Features\PromiseTracker\Domain\Charges\ChargeCalculator;
use App\Features\PromiseTracker\Domain\Charges\ChargeEligibility;
use App\Features\PromiseTracker\Domain\Charges\ChargeGuard;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Money\MoneyRangeException;
use App\Features\PromiseTracker\Domain\Queries\BalanceBreakdown;
use App\Features\PromiseTracker\Domain\Queries\ChargeAccrualHistory;
use App\Features\PromiseTracker\Domain\Queries\ChargeBudget;
use App\Features\PromiseTracker\Domain\Queries\ChargeTermsHash;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\ChargeProposalInvalidator;
use App\Features\PromiseTracker\Persistence\MovementConfirmation;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final readonly class GenerateCharges
{
    public function __construct(
        private ChargeCalculator $calculator,
        private ChargeGuard $chargeGuard,
        private ChargeEligibility $eligibility,
        private BalanceBreakdown $balanceBreakdown,
        private ChargeAccrualHistory $accrualHistory,
        private ChargeBudget $chargeBudget,
        private ChargeTermsHash $chargeTermsHash,
        private MovementConfirmation $movementConfirmation,
        private OutstandingBalance $outstandingBalance,
        private ActivityLogger $activityLogger,
        private ChargeProposalInvalidator $proposalInvalidator,
        private RecordWriteLock $writeLock,
    ) {}

    /**
     * @return array{generated: int, skipped: int}
     */
    public function forProfile(FinancialProfile $profile, CarbonInterface $today): array
    {
        $generated = 0;
        $skipped = 0;
        $obligations = Obligation::query()
            ->where('subject_type', SubjectType::Money->value)
            ->whereHas('record', fn (Builder $query): Builder => $query->where('profile_id', $profile->getKey())->where('is_archived', false))
            ->whereHas('chargeTerms')
            ->with(['record.profile', 'moneySubject', 'chargeTerms'])
            ->orderBy('id')
            ->get();

        foreach ($obligations as $obligation) {
            try {
                $generated += $this->forObligation($obligation, $today);
            } catch (MoneyRangeException $exception) {
                $skipped++;
                Log::notice('Automatic charges exceeded the supported monetary range.', [
                    'obligation_id' => $obligation->getKey(),
                    'reason' => $exception->getMessage(),
                ]);
            } catch (ValidationException $exception) {
                $skipped++;
                Log::notice('Automatic charges were skipped by the profile guard.', [
                    'obligation_id' => $obligation->getKey(),
                    'errors' => $exception->errors(),
                ]);
            }
        }

        return ['generated' => $generated, 'skipped' => $skipped];
    }

    public function forObligation(Obligation $obligation, CarbonInterface $today, ?User $actor = null): int
    {
        return DB::transaction(function () use ($obligation, $today, $actor): int {
            $lockedObligation = $this->writeLock->obligation($obligation);
            $lockedObligation->loadMissing('record.profile', 'moneySubject');
            if ($actor !== null) {
                Gate::forUser($actor)->authorize('recordMovement', $lockedObligation);
            }

            if ($lockedObligation->subject_type !== SubjectType::Money || $lockedObligation->moneySubject === null) {
                return 0;
            }

            $currency = (string) $lockedObligation->moneySubject->currency;
            if (! $this->eligibility->allows($lockedObligation, $this->outstandingBalance->forObligation($lockedObligation)[$currency] ?? 0)) {
                return 0;
            }

            $terms = ObligationChargeTerm::query()
                ->whereKey($lockedObligation->getKey())
                ->lockForUpdate()
                ->first();
            if (! $terms instanceof ObligationChargeTerm || ! in_array($terms->mode, ['auto_propose', 'auto_apply'], true)) {
                return 0;
            }

            $lockedObligation->setRelation('chargeTerms', $terms);
            $profile = $lockedObligation->record->profile;
            $this->chargeGuard->assertTermsAllowed(
                $profile,
                $terms->kind,
                $terms->basis,
                $terms->penalty_kind,
                $terms->fixed_total_agreed_upfront_at !== null,
            );

            $termsHash = $this->chargeTermsHash->forObligation($lockedObligation);
            $autoApplyAllowed = $this->chargeTermsHash->isAttested($terms, $termsHash);
            if ($terms->mode === 'auto_apply' && ! $autoApplyAllowed) {
                return 0;
            }

            $this->invalidateStalePenalties($lockedObligation, $terms, $currency, $termsHash);

            if ($terms->basis === 'fixed_total') {
                $generated = $this->generateFixedTotal(
                    $lockedObligation,
                    $terms,
                    $currency,
                    $termsHash,
                    $autoApplyAllowed,
                    $today,
                );
            } else {
                $generated = 0;
            }

            if ($this->isCompleteForAccrual($terms)) {
                $generated += $this->generateAccrualPeriods(
                    $lockedObligation,
                    $terms,
                    $currency,
                    $termsHash,
                    $today,
                    $autoApplyAllowed,
                );
            } elseif ($terms->basis !== 'fixed_total') {
                return $generated;
            }

            $generated += $this->generatePenalty(
                $lockedObligation,
                $terms,
                $currency,
                $termsHash,
                $today,
            );

            return $generated;
        });
    }

    private function generateFixedTotal(
        Obligation $obligation,
        ObligationChargeTerm $terms,
        string $currency,
        string $termsHash,
        bool $autoApplyAllowed,
        CarbonInterface $today,
    ): int {
        if (! $this->chargeGuard->allowsFixedTotal($terms)
            || $terms->fixed_total_posted_at !== null
            || $terms->total_payable_minor === null) {
            return 0;
        }

        $principalMinor = $this->principalTotal($obligation, $currency);
        $profitMinor = (int) $terms->total_payable_minor - $principalMinor;
        if ($profitMinor <= 0) {
            return 0;
        }

        $openingDate = $this->openingDate($obligation, $currency);
        if ($openingDate === null) {
            return 0;
        }

        $entry = MoneyEntry::ProfitCharge;
        $periodKey = $this->periodKey($obligation, $entry, $openingDate->toDateString());
        $remaining = $this->chargeBudget->remaining($obligation, $terms, $currency, exceptPeriodKey: $periodKey);
        if ($remaining !== null && $profitMinor > $remaining) {
            return 0;
        }

        $movement = $this->movementOnce($obligation, $entry, $currency, $profitMinor, $today, $periodKey, [
            'basis' => 'fixed_total',
            'basis_amount_minor' => $principalMinor,
            'total_payable_minor' => (int) $terms->total_payable_minor,
            'terms_hash' => $termsHash,
            'fixed_total' => true,
            'window_start' => $openingDate,
            'window_end' => $today->toDateString(),
        ]);

        if (! $movement->wasRecentlyCreated && $movement->status === MovementStatus::Voided) {
            return 0;
        }

        $created = $movement->wasRecentlyCreated;
        if ($terms->mode === 'auto_apply' && $autoApplyAllowed && $movement->status === MovementStatus::Proposed) {
            $movement->setRelation('obligation', $obligation);
            $this->movementConfirmation->confirm($movement, null, 'charge_auto_applied');
            $terms->forceFill(['fixed_total_posted_at' => now()])->save();
        } elseif ($movement->status === MovementStatus::Confirmed
            && is_string($movement->calculation['terms_hash'] ?? null)
            && hash_equals($termsHash, (string) $movement->calculation['terms_hash'])) {
            $terms->forceFill(['fixed_total_posted_at' => now()])->save();
        } elseif ($created) {
            $this->recordProposal($obligation, $movement, $termsHash);
        }

        return $created ? 1 : 0;
    }

    private function generateAccrualPeriods(
        Obligation $obligation,
        ObligationChargeTerm $terms,
        string $currency,
        string $termsHash,
        CarbonInterface $today,
        bool $autoApplyAllowed,
    ): int {
        $openingDate = $this->openingDate($obligation, $currency);
        if ($openingDate === null) {
            return 0;
        }

        $anchor = $openingDate->addDays((int) $terms->grace_days);
        $start = $terms->last_charge_on === null
            ? $anchor
            : CarbonImmutable::parse($terms->last_charge_on->toDateString());
        $confirmedThrough = $this->accrualHistory->confirmedThrough($obligation, $currency);
        if ($start->lessThan($anchor)) {
            $start = $anchor;
        }
        if ($confirmedThrough !== null && $confirmedThrough->greaterThan($start)) {
            $start = $confirmedThrough;
        }
        $endOfToday = CarbonImmutable::parse($today->toDateString());
        $next = $this->nextPeriod($anchor, $start, (string) $terms->period);
        $principal = $this->balanceBreakdown->forCurrency($obligation, $currency);
        $originalPrincipal = $this->principalTotal($obligation, $currency);
        $alreadyCharged = $principal['charges_in'];
        $reservedProposed = $this->chargeBudget->proposed($obligation, $currency);
        $generated = 0;
        $entry = $terms->kind === 'interest' ? MoneyEntry::InterestCharge : MoneyEntry::ProfitCharge;

        while (! $next->greaterThan($endOfToday)) {
            $calculation = $this->calculator->calculate(
                $terms,
                $currency,
                $start,
                $next,
                $originalPrincipal,
                $principal['unpaid_principal'],
                $alreadyCharged,
                $reservedProposed,
                $anchor,
            );
            if ($calculation['amount_minor'] <= 0) {
                if ($calculation['breakdown']['cap_remaining_before_minor'] === 0
                    || $calculation['breakdown']['whole_periods'] > 0
                    || $calculation['breakdown']['remainder_days'] === 0) {
                    break;
                }

                $start = $next;
                $next = $this->nextPeriod($anchor, $start, (string) $terms->period);
                $terms->forceFill([
                    'last_charge_on' => $start->toDateString(),
                    'next_charge_on' => $next->toDateString(),
                ])->save();

                continue;
            }

            $periodKey = $this->periodKey($obligation, $entry, $start->toDateString());
            $movement = $this->movementOnce(
                $obligation,
                $entry,
                $currency,
                $calculation['amount_minor'],
                $next,
                $periodKey,
                $calculation['breakdown'] + ['terms_hash' => $termsHash],
            );
            $created = $movement->wasRecentlyCreated;
            $wasProposed = $movement->status === MovementStatus::Proposed;

            if ($terms->mode === 'auto_apply' && $autoApplyAllowed && $movement->status === MovementStatus::Proposed) {
                $movement->setRelation('obligation', $obligation);
                $this->movementConfirmation->confirm($movement, null, 'charge_auto_applied');
            } elseif ($created) {
                $this->recordProposal($obligation, $movement, $termsHash);
            }

            if ($wasProposed && $movement->status === MovementStatus::Confirmed) {
                if (! $created) {
                    $reservedProposed = max(0, $reservedProposed - (int) $movement->amount_minor);
                }
                $alreadyCharged = Money::addMinor($alreadyCharged, $movement->amount_minor);
                $this->outstandingBalance->forget($obligation);
            } elseif ($created && $movement->status === MovementStatus::Proposed) {
                $reservedProposed = Money::addMinor($reservedProposed, $movement->amount_minor);
            }

            $generated += $created ? 1 : 0;
            $start = $next;
            $next = $this->nextPeriod($anchor, $start, (string) $terms->period);
            $terms->forceFill([
                'last_charge_on' => $start->toDateString(),
                'next_charge_on' => $next->toDateString(),
            ])->save();
        }

        return $generated;
    }

    private function generatePenalty(
        Obligation $obligation,
        ObligationChargeTerm $terms,
        string $currency,
        string $termsHash,
        CarbonInterface $today,
    ): int {
        if (! $obligation->due_on instanceof CarbonInterface || $terms->penalty_kind === 'none' || $terms->penalty_value === null) {
            return 0;
        }

        $start = $this->eligibility->penaltyStart($obligation, $terms);
        if ($start === null) {
            return 0;
        }
        $penaltyStart = CarbonImmutable::parse($start);
        $endOfToday = CarbonImmutable::parse($today->toDateString());
        if ($penaltyStart->greaterThan($endOfToday)) {
            return 0;
        }

        $amountMinor = (int) $terms->penalty_value;
        $calculation = [
            'penalty_kind' => $terms->penalty_kind,
            'penalty_value' => (int) $terms->penalty_value,
            'terms_hash' => $termsHash,
            'due_on' => $obligation->due_on->toDateString(),
            'window_start' => $penaltyStart->toDateString(),
            'window_end' => $endOfToday->toDateString(),
        ];
        if ($terms->penalty_kind === 'percent_of_overdue') {
            $this->chargeGuard->assertTermsAllowed(
                $obligation->record->profile,
                $terms->kind,
                $terms->basis,
                $terms->penalty_kind,
                $terms->fixed_total_agreed_upfront_at !== null,
            );
            $balance = $this->outstandingBalance->forObligation($obligation)[$currency] ?? 0;
            $overdueMinor = max(0, $balance);
            $rawPenalty = bcdiv(bcmul((string) $overdueMinor, (string) $terms->penalty_value, 12), '10000', 12);
            $amountMinor = Money::checkedMinor(bcadd($rawPenalty, '0.5', 0));
            $calculation['overdue_balance_minor'] = $overdueMinor;
            $calculation['basis_points'] = (int) $terms->penalty_value;
        }

        $this->invalidateStalePenalties($obligation, $terms, $currency, $termsHash);
        $entry = MoneyEntry::Penalty;
        $periodKey = $this->periodKey($obligation, $entry, $penaltyStart->toDateString());
        $remaining = $this->chargeBudget->remaining($obligation, $terms, $currency, exceptPeriodKey: $periodKey);
        if ($remaining !== null) {
            $calculation['cap_remaining_before_minor'] = $remaining;
            $calculation['cap_applied'] = $amountMinor > $remaining;
            $amountMinor = min($amountMinor, $remaining);
        }
        if ($amountMinor <= 0) {
            return 0;
        }

        $movement = $this->movementOnce(
            $obligation,
            $entry,
            $currency,
            $amountMinor,
            $endOfToday,
            $periodKey,
            $calculation,
        );
        if ($movement->wasRecentlyCreated) {
            $this->recordProposal($obligation, $movement, $termsHash);

            return 1;
        }

        return 0;
    }

    private function invalidateStalePenalties(Obligation $obligation, ObligationChargeTerm $terms, string $currency, string $termsHash): void
    {
        $balance = $this->outstandingBalance->forObligation($obligation)[$currency] ?? 0;
        $proposals = $obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)
            ->where('status', MovementStatus::Proposed->value)->whereNotNull('period_key')->lockForUpdate()->get();
        foreach ($proposals as $proposal) {
            if (! $this->eligibility->penaltyIsCurrent($obligation, $terms, $proposal, $balance, $termsHash)) {
                $this->proposalInvalidator->invalidate($obligation, $proposal, null, 'Overdue penalty calculation changed');
            }
        }
    }

    /** @param array<string, mixed> $calculation */
    private function movementOnce(
        Obligation $obligation,
        MoneyEntry $entry,
        string $currency,
        int $amountMinor,
        CarbonInterface $occurredOn,
        string $periodKey,
        array $calculation,
    ): MoneyMovement {
        $attributes = [
            'entry' => $entry,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'occurred_on' => $occurredOn->toDateString(),
            'status' => MovementStatus::Proposed,
            'note' => 'Automatically generated charge',
            'calculation' => $calculation,
            'recorded_by' => $obligation->record->profile->owner_user_id,
        ];
        $movement = $obligation->moneyMovements()->firstOrCreate(['period_key' => $periodKey], $attributes);
        if ($movement->status === MovementStatus::Voided && $movement->void_reason === ChargeProposalInvalidator::DISMISSED_REASON
            && (($movement->calculation['terms_hash'] ?? null) !== ($calculation['terms_hash'] ?? null)
                || ($entry === MoneyEntry::Penalty && (($movement->calculation['due_on'] ?? null) !== ($calculation['due_on'] ?? null)
                    || ($movement->calculation['overdue_balance_minor'] ?? null) !== ($calculation['overdue_balance_minor'] ?? null))))) {
            $this->proposalInvalidator->releaseChangedDismissal($obligation, $movement);

            return $obligation->moneyMovements()->create(['period_key' => $periodKey] + $attributes);
        }

        return $movement;
    }

    private function recordProposal(Obligation $obligation, MoneyMovement $movement, string $termsHash): void
    {
        $this->activityLogger->record(
            $obligation->record->profile,
            null,
            $movement,
            'charge_proposed',
            after: [
                'entry' => $movement->entry->value,
                'amount_minor' => $movement->amount_minor,
                'currency' => $movement->currency,
                'terms_hash' => $termsHash,
                'period_key' => $movement->period_key,
                'calculation' => $movement->calculation,
            ],
        );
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

    private function openingDate(Obligation $obligation, string $currency): ?CarbonImmutable
    {
        $date = MoneyMovement::query()
            ->where('obligation_id', $obligation->getKey())
            ->where('currency', $currency)
            ->where('status', MovementStatus::Confirmed->value)
            ->whereIn('entry', [MoneyEntry::OpeningBalance->value, MoneyEntry::Advance->value])
            ->orderBy('occurred_on')
            ->value('occurred_on');

        return $date === null ? null : CarbonImmutable::parse((string) $date);
    }

    private function isCompleteForAccrual(ObligationChargeTerm $terms): bool
    {
        $rate = $terms->rate === null ? null : (string) $terms->rate;

        return in_array($terms->kind, ['interest', 'profit'], true)
            && in_array($terms->basis, ['flat', 'reducing_simple'], true)
            && in_array($terms->period, ['daily', 'monthly', 'yearly'], true)
            && $rate !== null
            && is_numeric($rate)
            && bccomp($rate, '0', 8) > 0;
    }

    private function nextPeriod(CarbonImmutable $anchor, CarbonImmutable $date, string $period): CarbonImmutable
    {
        return ChargeAnniversary::nextAfter($anchor, $date, $period);
    }

    private function periodKey(Obligation $obligation, MoneyEntry $entry, string $periodStart): string
    {
        return $obligation->getKey().':'.$entry->value.':'.$periodStart;
    }
}
