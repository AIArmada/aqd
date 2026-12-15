<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\SaveChargeTermsData;
use App\Features\PromiseTracker\Actions\Money\ConfirmProposedMovement;
use App\Features\PromiseTracker\Actions\Money\DismissProposedMovement;
use App\Features\PromiseTracker\Actions\Money\GenerateCharges;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Obligations\SaveChargeTerms;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait ManagesPromiseCharges
{
    public string $manualChargeEntry = 'fee';

    public string $manualChargeAmount = '';

    public string $manualChargeOccurredOn = '';

    public string $manualChargeNote = '';

    public string $chargeCurrency = 'MYR';

    public string $chargeMode = 'none';

    public string $chargeKind = 'none';

    public string $chargeRate = '';

    public ?string $chargeBasis = null;

    public string $chargePeriod = 'monthly';

    public int $chargeGraceDays = 0;

    public string $chargeCap = '';

    public string $chargeTotalPayable = '';

    public string $chargePenaltyKind = 'none';

    public string $chargePenaltyValue = '';

    public string $chargeAllocationOrder = 'charges_first';

    public bool $chargeIsFormal = false;

    public bool $fixedTotalAgreedUpfront = false;

    public string $manualChargeSubmissionKey = '';

    /** @var array<string, string> */
    public array $proposedSubmissionKeys = [];

    public function updatedChargeTotalPayable(string $value): void
    {
        $this->fixedTotalAgreedUpfront = false;
    }

    public function recordManualCharge(RecordMoneyMovement $recordMovement): void
    {
        $this->validate([
            'manualChargeEntry' => ['required', 'in:interest_charge,profit_charge,fee,penalty'],
            'manualChargeAmount' => ['required', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'manualChargeOccurredOn' => ['required', 'date_format:Y-m-d'],
            'manualChargeNote' => ['nullable', 'string', 'max:4000'],
        ]);

        $obligation = $this->moneyObligation();
        try {
            $money = Money::parseMajor($this->manualChargeAmount, (string) $obligation->requireMoneySubject()->currency);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['manualChargeAmount' => $exception->getMessage()]);
        }
        if ($money->amountMinor <= 0) {
            throw ValidationException::withMessages(['manualChargeAmount' => __('promises.positive_charge_amount')]);
        }

        $entry = MoneyEntry::from($this->manualChargeEntry);
        $recordMovement->handle($this->user(), $obligation, RecordMovementData::confirmed(
            $money->amountMinor,
            $money->currency,
            $entry,
            $this->manualChargeOccurredOn,
            $this->manualChargeNote === '' ? null : $this->manualChargeNote,
            activityAction: 'manual_charge_recorded',
        ), $this->manualChargeSubmissionKey !== '' ? $this->manualChargeSubmissionKey : $this->manualChargeSubmissionKey = (string) Str::uuid());
        $this->manualChargeSubmissionKey = (string) Str::uuid();
        $this->manualChargeAmount = '';
        $this->manualChargeNote = '';
        $this->record->refresh();
    }

    public function saveChargeTerms(SaveChargeTerms $saveChargeTerms): void
    {
        $obligation = $this->moneyObligation();
        $saveChargeTerms->handle($this->user(), $obligation, SaveChargeTermsData::fromInput($this->chargeInput()));
        $this->record->refresh();
        $this->loadChargeForm();
    }

    public function generateChargesNow(GenerateCharges $generateCharges): void
    {
        $obligation = $this->moneyObligation();
        $generateCharges->forObligation($obligation, now($this->profile->timezone), $this->user());
        $this->record->refresh();
    }

    public function confirmProposedCharge(string $movementId, ConfirmProposedMovement $confirmMovement): void
    {
        abort_unless(Str::isUuid($movementId), 404);
        $movement = $this->moneyObligation()->moneyMovements()->whereKey($movementId)->firstOrFail();
        $confirmMovement->handle($this->user(), $movement, $this->proposedSubmissionKeys[$movementId] ??= (string) Str::uuid());
        $this->proposedSubmissionKeys[$movementId] = (string) Str::uuid();
        $this->record->refresh();
    }

    public function dismissProposedCharge(string $movementId, DismissProposedMovement $dismissMovement): void
    {
        abort_unless(Str::isUuid($movementId), 404);
        $movement = $this->moneyObligation()->moneyMovements()->whereKey($movementId)->firstOrFail();
        $dismissMovement->handle($this->user(), $movement, $this->proposedSubmissionKeys[$movementId] ??= (string) Str::uuid());
        $this->proposedSubmissionKeys[$movementId] = (string) Str::uuid();
        $this->record->refresh();
    }

    /** @return array<string, string|int|bool|null> */
    private function chargeInput(): array
    {
        return [
            'currency' => $this->chargeCurrency,
            'mode' => $this->chargeMode,
            'kind' => $this->chargeKind,
            'rate' => $this->chargeRate,
            'basis' => $this->chargeBasis,
            'period' => $this->chargePeriod,
            'graceDays' => $this->chargeGraceDays,
            'cap' => $this->chargeCap,
            'totalPayable' => $this->chargeTotalPayable,
            'penaltyKind' => $this->chargePenaltyKind,
            'penaltyValue' => $this->chargePenaltyValue,
            'allocationOrder' => $this->chargeAllocationOrder,
            'isFormal' => $this->chargeIsFormal,
            'fixedTotalAgreedUpfront' => $this->fixedTotalAgreedUpfront,
        ];
    }

    private function loadChargeForm(): void
    {
        $this->reset([
            'chargeCurrency', 'chargeMode', 'chargeKind', 'chargeRate', 'chargeBasis', 'chargePeriod',
            'chargeGraceDays', 'chargeCap', 'chargeTotalPayable', 'chargePenaltyKind', 'chargePenaltyValue',
            'chargeAllocationOrder', 'chargeIsFormal', 'fixedTotalAgreedUpfront',
        ]);
        $obligation = $this->record->obligations()
            ->whereKey($this->selectedObligationId)
            ->where('subject_type', SubjectType::Money->value)
            ->with(['moneySubject', 'chargeTerms'])
            ->first();
        if (! $obligation instanceof Obligation || $obligation->moneySubject === null) {
            return;
        }

        $this->chargeCurrency = (string) $obligation->requireMoneySubject()->currency;
        $terms = $obligation->chargeTerms;
        if (! $terms instanceof ObligationChargeTerm) {
            return;
        }

        $this->chargeMode = $terms->mode;
        $this->chargeKind = $terms->kind;
        $this->chargeRate = $terms->rate === null ? '' : (string) $terms->rate;
        $this->chargeBasis = $terms->basis;
        $this->chargePeriod = $terms->period ?? 'monthly';
        $this->chargeGraceDays = (int) $terms->grace_days;
        $this->chargeCap = $terms->cap_minor === null ? '' : $this->minorAsMajor((int) $terms->cap_minor, $this->chargeCurrency);
        $this->chargeTotalPayable = $terms->total_payable_minor === null
            ? ''
            : $this->minorAsMajor((int) $terms->total_payable_minor, $this->chargeCurrency);
        $this->chargePenaltyKind = $terms->penalty_kind;
        $this->chargePenaltyValue = $terms->penalty_value === null
            ? ''
            : ($terms->penalty_kind === 'fixed'
                ? $this->minorAsMajor((int) $terms->penalty_value, $this->chargeCurrency)
                : (string) $terms->penalty_value);
        $this->chargeAllocationOrder = $terms->allocation_order;
        $this->chargeIsFormal = $terms->is_formal;
        $this->fixedTotalAgreedUpfront = $terms->fixed_total_agreed_upfront_at !== null;

        if ($this->profile->interest_free_mode) {
            if ($this->chargeKind === 'interest' || ($this->chargeKind === 'profit' && $this->chargeBasis !== 'fixed_total')) {
                $this->chargeKind = 'none';
                $this->chargeBasis = null;
                $this->chargeRate = '';
            }
            if ($this->chargePenaltyKind === 'percent_of_overdue') {
                $this->chargePenaltyKind = 'none';
                $this->chargePenaltyValue = '';
            }
        }
    }

    private function minorAsMajor(int $amountMinor, string $currency): string
    {
        $precision = Money::precisionFor($currency);
        if ($precision === 0) {
            return (string) $amountMinor;
        }

        $divisor = 10 ** $precision;

        return intdiv($amountMinor, $divisor).'.'.str_pad((string) ($amountMinor % $divisor), $precision, '0', STR_PAD_LEFT);
    }
}
