<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Actions\Data\SaveChargeTermsData;
use App\Features\PromiseTracker\Domain\Charges\ChargeAnniversary;
use App\Features\PromiseTracker\Domain\Charges\ChargeCalculator;
use App\Features\PromiseTracker\Domain\Charges\ChargeEligibility;
use App\Features\PromiseTracker\Domain\Charges\ChargeGuard;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

final readonly class ChargeSchedulePreview
{
    public function __construct(
        private ChargeCalculator $calculator,
        private BalanceBreakdown $balanceBreakdown,
        private ChargeAccrualHistory $accrualHistory,
        private ChargeBudget $chargeBudget,
        private ChargeGuard $chargeGuard,
        private ChargeEligibility $eligibility,
        private OutstandingBalance $outstandingBalance,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return list<array{period_start: string, period_end: string, amount_minor: int, currency: string, basis: string, estimated: bool}>
     */
    public function forDraft(Obligation $obligation, array $input, CarbonInterface $fromDate): array
    {
        if (! in_array($input['mode'] ?? null, ['auto_propose', 'auto_apply'], true)) {
            return [];
        }

        try {
            $data = SaveChargeTermsData::fromInput($input);
            $this->chargeGuard->assertTermsAllowed(
                $obligation->record->profile,
                $data->kind,
                $data->basis,
                $data->penaltyKind,
                $data->fixedTotalAgreedUpfront,
            );
        } catch (ValidationException) {
            return [];
        }

        if ($data->currency !== $obligation->moneySubject?->currency || $data->kind === 'none'
            || $data->basis === null || $data->period === null
            || ($data->basis === 'fixed_total' && $data->kind !== 'profit')) {
            return [];
        }

        $stored = $obligation->chargeTerms;
        $terms = new ObligationChargeTerm([
            'obligation_id' => $obligation->getKey(),
            'mode' => $data->mode,
            'kind' => $data->kind,
            'rate' => $data->rate,
            'basis' => $data->basis,
            'period' => $data->period,
            'grace_days' => $data->graceDays,
            'cap_minor' => $data->capMinor,
            'total_payable_minor' => $data->totalPayableMinor,
            'allocation_order' => $data->allocationOrder,
            'fixed_total_posted_at' => $stored?->fixed_total_posted_at,
            'last_charge_on' => $stored?->last_charge_on,
            'next_charge_on' => $stored?->next_charge_on,
        ]);

        return $this->forTerms($obligation, $terms, $data->currency, $fromDate);
    }

    /**
     * @return list<array{
     *     period_start: string,
     *     period_end: string,
     *     amount_minor: int,
     *     currency: string,
     *     basis: string,
     *     estimated: bool
     * }>
     */
    public function forTerms(
        Obligation $obligation,
        ObligationChargeTerm $terms,
        string $currency,
        ?CarbonInterface $fromDate = null,
    ): array {
        if (! $this->eligibility->allows($obligation, $this->outstandingBalance->forObligation($obligation)[$currency] ?? 0)) {
            return [];
        }

        $today = CarbonImmutable::parse(($fromDate ?? today())->toDateString());
        $principalMinor = $this->principalTotal($obligation, $currency);
        $previewObligation = clone $obligation;
        $previewObligation->setRelation('chargeTerms', $terms);
        $balance = $this->balanceBreakdown->forCurrency($previewObligation, $currency);
        $alreadyCharged = $balance['charges_in'];
        $reservedProposed = $this->chargeBudget->proposed($obligation, $currency);

        if ($terms->basis === 'fixed_total') {
            if ($terms->fixed_total_posted_at !== null || $terms->total_payable_minor === null) {
                return [];
            }

            $profitMinor = (int) $terms->total_payable_minor - $principalMinor;
            $remaining = $this->chargeBudget->remaining($obligation, $terms, $currency);
            if ($profitMinor <= 0 || ($remaining !== null && $profitMinor > $remaining)) {
                return [];
            }

            return [[
                'period_start' => $today->toDateString(),
                'period_end' => $today->toDateString(),
                'amount_minor' => $profitMinor,
                'currency' => $currency,
                'basis' => 'fixed_total',
                'estimated' => true,
            ]];
        }

        $rate = $terms->rate === null ? null : (string) $terms->rate;
        if (! in_array($terms->basis, ['flat', 'reducing_simple'], true)
            || ! in_array($terms->period, ['daily', 'monthly', 'yearly'], true)
            || $rate === null
            || ! is_numeric($rate)
            || preg_match('/^\d{1,4}(?:\.\d{1,8})?$/D', $rate) !== 1
            || bccomp($rate, '0', 8) <= 0) {
            return [];
        }

        $openingDate = $this->openingDate($obligation, $currency);
        if ($openingDate === null) {
            return [];
        }

        $anchor = $openingDate->addDays((int) $terms->grace_days);
        $confirmedThrough = $this->accrualHistory->confirmedThrough($obligation, $currency);
        $hasGeneratedSchedule = $terms->last_charge_on !== null || $terms->next_charge_on !== null || $confirmedThrough !== null;
        $initialStart = $terms->last_charge_on === null
            ? $anchor
            : CarbonImmutable::parse($terms->last_charge_on->toDateString());
        if ($initialStart->lessThan($anchor)) {
            $initialStart = $anchor;
        }
        if ($confirmedThrough !== null && $confirmedThrough->greaterThan($initialStart)) {
            $initialStart = $confirmedThrough;
        }
        $start = $initialStart;
        if ($hasGeneratedSchedule) {
            $next = $this->nextPeriod($anchor, $start, (string) $terms->period);
            while (! $next->greaterThan($today)) {
                $start = $next;
                $next = $this->nextPeriod($anchor, $start, (string) $terms->period);
            }
        } else {
            $start = $initialStart->greaterThan($today) ? $initialStart : $today;
            $next = $this->nextPeriod($start, $start, (string) $terms->period);
        }

        $preview = [];
        $calculationAnchor = $hasGeneratedSchedule ? $anchor : $start;
        while (count($preview) < 6) {
            $calculation = $this->calculator->calculate(
                $terms,
                $currency,
                $start,
                $next,
                $principalMinor,
                $balance['unpaid_principal'],
                $alreadyCharged,
                $reservedProposed,
                $calculationAnchor,
            );
            if ($calculation['amount_minor'] <= 0) {
                if ($calculation['breakdown']['cap_remaining_before_minor'] === 0
                    || $calculation['breakdown']['whole_periods'] > 0
                    || $calculation['breakdown']['remainder_days'] === 0) {
                    break;
                }

                $start = $next;
                $next = $this->nextPeriod($calculationAnchor, $start, (string) $terms->period);

                continue;
            }

            $preview[] = [
                'period_start' => $start->toDateString(),
                'period_end' => $next->toDateString(),
                'amount_minor' => $calculation['amount_minor'],
                'currency' => $currency,
                'basis' => (string) $terms->basis,
                'estimated' => true,
            ];
            $reservedProposed = Money::addMinor($reservedProposed, $calculation['amount_minor']);
            $start = $next;
            $next = $this->nextPeriod($calculationAnchor, $start, (string) $terms->period);
        }

        return $preview;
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

    private function nextPeriod(CarbonImmutable $anchor, CarbonImmutable $date, string $period): CarbonImmutable
    {
        return ChargeAnniversary::nextAfter($anchor, $date, $period);
    }
}
