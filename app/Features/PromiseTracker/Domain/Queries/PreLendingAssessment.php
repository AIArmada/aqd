<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use InvalidArgumentException;

/**
 * Pre-commitment buffer check for a proposed new outflow.
 *
 * Pure buffer arithmetic over the caller's stated liquid cash, protected
 * essentials and current payable exposure. It assumes the proposed amount is
 * not repaid within the horizon and says nothing about any person's
 * creditworthiness; protected traits and contact data are never inputs.
 */
final readonly class PreLendingAssessment
{
    public function __construct(
        private OutstandingBalance $outstandingBalance,
        private RecordVisibilityQuery $recordVisibilityQuery,
    ) {}

    /**
     * @return array{
     *     currency: string,
     *     horizon_days: int,
     *     liquid_cash_minor: int,
     *     proposed_minor: int,
     *     protected_minor: int,
     *     exposure_minor: int,
     *     open_payable_count: int,
     *     remaining_buffer_minor: int,
     *     concentration_bps: int,
     *     has_other_currency_exposure: bool,
     *     verdict: string,
     *     assumptions: list<string>,
     * }
     */
    public function assess(User $user, BudgetPeriod $period, int $liquidCashMinor, int $proposedMinor, int $horizonDays): array
    {
        if ($liquidCashMinor < 0 || $proposedMinor <= 0) {
            throw new InvalidArgumentException('Cash inputs must be positive.');
        }

        if ($horizonDays < 1 || $horizonDays > CashFlowOptions::MAX_HORIZON_DAYS) {
            throw new InvalidArgumentException('Horizon must be between 1 and '.CashFlowOptions::MAX_HORIZON_DAYS.' days.');
        }

        $period->loadMissing('profile');
        $exposure = $this->payableExposure($user, $period);
        $protected = Money::addMinor($period->essential_minor, $period->reserve_minor);
        $remaining = Money::addMinor(Money::addMinor($liquidCashMinor, -$protected), -$proposedMinor);
        $denominator = Money::addMinor($proposedMinor, $exposure['total_minor']);

        $verdict = 'plans.prelending_insufficient';
        if ($remaining >= 0) {
            $verdict = $denominator > 0 && intdiv($proposedMinor * 10000, $denominator) >= 5000
                ? 'plans.prelending_concentrated'
                : 'plans.prelending_buffer_ok';
        }

        return [
            'currency' => $period->currency,
            'horizon_days' => $horizonDays,
            'liquid_cash_minor' => $liquidCashMinor,
            'proposed_minor' => $proposedMinor,
            'protected_minor' => $protected,
            'exposure_minor' => $exposure['total_minor'],
            'open_payable_count' => $exposure['count'],
            'remaining_buffer_minor' => $remaining,
            'concentration_bps' => $denominator > 0 ? intdiv($proposedMinor * 10000, $denominator) : 0,
            'has_other_currency_exposure' => $exposure['has_other_currency'],
            'verdict' => $verdict,
            'assumptions' => [
                'plans.assumption_prelending_no_repayment',
                'plans.assumption_protected_first',
                'plans.assumption_confirmed_only',
            ],
        ];
    }

    /** @return array{total_minor: int, count: int, has_other_currency: bool} */
    private function payableExposure(User $user, BudgetPeriod $period): array
    {
        $visibleRecords = $this->recordVisibilityQuery->forProfile($period->profile, $user)
            ->where('is_archived', false)
            ->select('records.id');
        $obligations = Obligation::query()
            ->whereIn('record_id', $visibleRecords)
            ->where('subject_type', SubjectType::Money->value)
            ->where('status', ObligationStatus::Open->value)
            ->activeKind()
            ->orderBy('id')
            ->get();
        $balances = $this->outstandingBalance->forObligations($obligations);

        $total = 0;
        $count = 0;
        $hasOtherCurrency = false;
        foreach ($obligations as $obligation) {
            foreach ($balances[(string) $obligation->getKey()] ?? [] as $currency => $signedBalance) {
                if ($signedBalance === 0) {
                    continue;
                }
                if ($currency !== $period->currency) {
                    $hasOtherCurrency = true;

                    continue;
                }
                if ($obligation->direction->forBalance($signedBalance) === Direction::Payable) {
                    $total = Money::addMinor($total, abs($signedBalance));
                    $count++;
                }
            }
        }

        return ['total_minor' => $total, 'count' => $count, 'has_other_currency' => $hasOtherCurrency];
    }
}
