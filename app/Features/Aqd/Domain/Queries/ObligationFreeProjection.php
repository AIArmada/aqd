<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Queries;

use App\Features\Aqd\Domain\Charges\AnnualRate;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Enums\MoneyEntry;
use App\Features\Aqd\Domain\Enums\MovementStatus;
use App\Features\Aqd\Domain\Enums\ObligationStatus;
use App\Features\Aqd\Domain\Enums\PartyRole;
use App\Features\Aqd\Domain\Enums\PlanStrategy;
use App\Features\Aqd\Domain\Enums\SubjectType;
use App\Features\Aqd\Domain\Money\Money;
use App\Features\Aqd\Models\BudgetPeriod;
use App\Features\Aqd\Models\MoneyMovement;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\ObligationChargeTerm;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

final readonly class ObligationFreeProjection
{
    public function __construct(
        private OutstandingBalance $outstandingBalance,
        private BalanceBreakdown $balanceBreakdown,
        private RecordVisibilityQuery $recordVisibilityQuery,
    ) {}

    /**
     * @return array{
     *     months_to_free: int|null,
     *     total_estimated_charges_minor: int,
     *     extra_capacity_minor: int,
     *     extra_months_to_free: int|null,
     *     months_earlier: int|null,
     *     charges_saved_minor: int|null,
     *     collect_first: list<array{title: string, party: string, amount_minor: int, currency: string}>
     * }
     */
    public function forPeriod(User $user, BudgetPeriod $period, PlanStrategy $strategy): array
    {
        $records = $this->recordVisibilityQuery
            ->forProfile($period->profile, $user)
            ->where('is_archived', false)
            ->with(['partyLinks.party', 'obligations.chargeTerms', 'obligations.moneySubject'])
            ->get();
        $obligations = $records->flatMap(static fn (Record $record): EloquentCollection => $record->obligations);
        $breakdowns = $this->balanceBreakdown->forObligations($obligations);
        $openMoneyObligations = $obligations->filter(
            static fn (Obligation $obligation): bool => $obligation->subject_type === SubjectType::Money && $obligation->status === ObligationStatus::Open && $obligation->isActive(),
        )->values();
        $balances = $this->outstandingBalance->forObligations($openMoneyObligations);
        $recordsById = $records->keyBy('id');
        $today = CarbonImmutable::parse(today($period->profile->timezone)->toDateString());
        $graceObligationIds = $obligations->filter(
            static fn (Obligation $obligation): bool => $obligation->chargeTerms instanceof ObligationChargeTerm
                && $obligation->chargeTerms->grace_days > 0,
        )->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())
            ->values()
            ->all();
        $openingDates = $graceObligationIds === []
            ? []
            : MoneyMovement::query()
                ->whereIn('obligation_id', $graceObligationIds)
                ->where('currency', $period->currency)
                ->where('status', MovementStatus::Confirmed->value)
                ->whereIn('entry', [MoneyEntry::OpeningBalance->value, MoneyEntry::Advance->value])
                ->selectRaw('obligation_id, MIN(occurred_on) AS opening_on')
                ->groupBy('obligation_id')
                ->pluck('opening_on', 'obligation_id')
                ->map(static fn (mixed $openingOn): CarbonImmutable => CarbonImmutable::parse((string) $openingOn))
                ->all();
        /** @var list<array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int}> $payables */
        $payables = [];
        /** @var list<array{title: string, party: string, amount_minor: int, currency: string}> $receivables */
        $receivables = [];

        foreach ($openMoneyObligations as $obligation) {
            $signedBalance = $balances[(string) $obligation->getKey()][$period->currency] ?? 0;
            if ($signedBalance === 0) {
                continue;
            }
            $balance = abs($signedBalance);
            if ($obligation->direction->forBalance($signedBalance) === Direction::Receivable) {
                $record = $recordsById->get($obligation->record_id);
                if ($record === null) {
                    continue;
                }
                $party = $record->partyLinks
                    ->first(fn ($link): bool => $link->role === PartyRole::Counterparty && $link->is_primary)?->party;
                $receivables[] = [
                    'title' => $record->title,
                    'party' => $party->display_name ?? '',
                    'amount_minor' => $balance,
                    'currency' => $period->currency,
                ];

                continue;
            }

            $originalDirection = $signedBalance > 0;
            $breakdown = $originalDirection ? ($breakdowns[(string) $obligation->getKey()][$period->currency] ?? [
                'principal_in' => 0,
                'charges_in' => 0,
                'unpaid_charges' => 0,
            ]) : ['principal_in' => 0, 'charges_in' => 0, 'unpaid_charges' => 0];
            $chargeBalance = min($balance, $breakdown['unpaid_charges']);
            $terms = $originalDirection && $obligation->moneySubject?->currency === $period->currency ? $obligation->chargeTerms : null;
            $capRemaining = $terms instanceof ObligationChargeTerm && $terms->cap_minor !== null
                ? max(0, (int) $terms->cap_minor - (int) $breakdown['charges_in'])
                : null;
            $payables[] = [
                'id' => (string) $obligation->getKey(),
                'title' => $obligation->title,
                'due_on' => $originalDirection ? ($obligation->due_on?->getTimestamp() ?? PHP_INT_MAX) : PHP_INT_MAX,
                'balance' => $balance,
                'principal_remaining' => max(0, $balance - $chargeBalance),
                'charges_remaining' => $chargeBalance,
                'original_principal' => max(0, $breakdown['principal_in']),
                'annual_rate' => $terms === null ? '0' : $this->annualRate($obligation),
                'basis' => $terms->basis ?? null,
                'allocation_order' => $terms->allocation_order ?? 'charges_first',
                'cap_remaining' => $capRemaining,
                'grace_months_remaining' => $this->graceMonthsRemaining(
                    $openingDates[(string) $obligation->getKey()] ?? null,
                    $terms instanceof ObligationChargeTerm ? (int) $terms->grace_days : 0,
                    $today,
                ),
            ];
        }

        usort($receivables, static fn (array $left, array $right): int => $right['amount_minor'] <=> $left['amount_minor']);
        $base = $this->simulate($payables, $period->capacity(), $strategy);
        $extraCapacity = Money::checkedMinor(bcdiv(bcadd(bcmul((string) $period->capacity(), '110', 0), '99', 0), '100', 0));
        $extra = $this->simulate($payables, $extraCapacity, $strategy);

        return [
            'months_to_free' => $base['months'],
            'total_estimated_charges_minor' => $base['charges'],
            'extra_capacity_minor' => $extraCapacity,
            'extra_months_to_free' => $extra['months'],
            'months_earlier' => $base['months'] !== null && $extra['months'] !== null ? max(0, $base['months'] - $extra['months']) : null,
            'charges_saved_minor' => $base['months'] !== null && $extra['months'] !== null ? max(0, $base['charges'] - $extra['charges']) : null,
            'collect_first' => array_slice($receivables, 0, 3),
        ];
    }

    /** @param list<array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int}> $initialPayables
     * @return array{months: int|null, charges: int}
     */
    private function simulate(array $initialPayables, int $capacity, PlanStrategy $strategy): array
    {
        $payables = array_values(array_filter($initialPayables, static fn (array $payable): bool => (int) $payable['balance'] > 0));
        if ($payables === []) {
            return ['months' => 0, 'charges' => 0];
        }

        $estimatedCharges = 0;
        for ($month = 1; $month <= 600; $month++) {
            foreach ($payables as &$payable) {
                $charge = $month <= $payable['grace_months_remaining']
                    ? 0
                    : $this->monthlyCharge($payable);
                if ($payable['cap_remaining'] !== null) {
                    $payable['cap_remaining'] = max(0, $payable['cap_remaining'] - $charge);
                }
                $payable['charges_remaining'] = Money::addMinor($payable['charges_remaining'], $charge);
                $payable['balance'] = Money::addMinor($payable['principal_remaining'], $payable['charges_remaining']);
                $estimatedCharges = Money::addMinor($estimatedCharges, $charge);
            }
            unset($payable);

            $payables = $this->sortPayables($payables, $strategy);
            $remainingCapacity = $capacity;
            foreach ($payables as &$payable) {
                if ($remainingCapacity <= 0) {
                    break;
                }
                $paid = min($remainingCapacity, (int) $payable['balance']);
                $this->applyPayment($payable, $paid);
                $remainingCapacity -= $paid;
            }
            unset($payable);
            $payables = array_values(array_filter($payables, static fn (array $payable): bool => (int) $payable['balance'] > 0));
            if ($payables === []) {
                return ['months' => $month, 'charges' => $estimatedCharges];
            }
        }

        return ['months' => null, 'charges' => $estimatedCharges];
    }

    /** @param array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int} $payable */
    private function monthlyCharge(array $payable): int
    {
        $basis = (string) ($payable['basis'] ?? '');
        $annualRate = (string) $payable['annual_rate'];
        if (bccomp($annualRate, '0', 12) === 0 || $basis === 'fixed_total') {
            return 0;
        }

        $amount = match ($basis) {
            'flat' => (int) $payable['principal_remaining'] > 0 ? (int) $payable['original_principal'] : 0,
            'reducing_simple' => (int) $payable['principal_remaining'],
            default => 0,
        };
        if ($amount <= 0) {
            return 0;
        }

        $raw = bcdiv(bcmul((string) $amount, $annualRate, 12), '12', 12);

        $rounded = bcadd($raw, '0.5', 0);
        $cap = $payable['cap_remaining'];

        return $cap !== null && bccomp($rounded, (string) $cap, 0) > 0 ? $cap : Money::checkedMinor($rounded);
    }

    /** @param array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int} $payable */
    private function applyPayment(array &$payable, int $amount): void
    {
        if ($payable['allocation_order'] === 'principal_first') {
            $principalPaid = min($amount, (int) $payable['principal_remaining']);
            $payable['principal_remaining'] = (int) $payable['principal_remaining'] - $principalPaid;
            $payable['charges_remaining'] = max(0, (int) $payable['charges_remaining'] - ($amount - $principalPaid));
        } else {
            $chargesPaid = min($amount, (int) $payable['charges_remaining']);
            $payable['charges_remaining'] = (int) $payable['charges_remaining'] - $chargesPaid;
            $payable['principal_remaining'] = max(0, (int) $payable['principal_remaining'] - ($amount - $chargesPaid));
        }
        $payable['balance'] = Money::addMinor($payable['principal_remaining'], $payable['charges_remaining']);
    }

    /** @param list<array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int}> $payables
     * @return list<array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int}>
     */
    private function sortPayables(array $payables, PlanStrategy $strategy): array
    {
        usort($payables, static function (array $left, array $right) use ($strategy): int {
            $strategyOrder = match ($strategy) {
                PlanStrategy::DueDate => 0,
                PlanStrategy::Snowball => (int) $left['balance'] <=> (int) $right['balance'],
                PlanStrategy::Avalanche => bccomp($right['annual_rate'], $left['annual_rate'], 12),
            };

            $dateOrder = (int) $left['due_on'] <=> (int) $right['due_on'];
            $dueDateBalanceOrder = $strategy === PlanStrategy::DueDate
                ? (int) $right['balance'] <=> (int) $left['balance']
                : 0;

            return $strategyOrder
                ?: $dateOrder
                ?: $dueDateBalanceOrder
                ?: strcmp((string) $left['id'], (string) $right['id']);
        });

        return $payables;
    }

    /** @return numeric-string */
    private function annualRate(Obligation $obligation): string
    {
        return AnnualRate::fromTerms($obligation->chargeTerms);
    }

    private function graceMonthsRemaining(?CarbonImmutable $openingDate, int $graceDays, CarbonImmutable $today): int
    {
        if ($graceDays <= 0 || $openingDate === null) {
            return 0;
        }

        $graceEndsOn = $openingDate->addDays($graceDays);
        if (! $graceEndsOn->greaterThan($today)) {
            return 0;
        }

        return (int) ceil((int) $today->diff($graceEndsOn)->days / 30);
    }
}
