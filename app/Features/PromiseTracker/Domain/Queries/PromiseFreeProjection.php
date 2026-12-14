<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

final readonly class PromiseFreeProjection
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
            static fn (Obligation $obligation): bool => $obligation->subject_type === SubjectType::Money && $obligation->status === ObligationStatus::Open,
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

    /** @param list<array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int}> $initialPromises
     * @return array{months: int|null, charges: int}
     */
    private function simulate(array $initialPromises, int $capacity, PlanStrategy $strategy): array
    {
        $promises = array_values(array_filter($initialPromises, static fn (array $promise): bool => (int) $promise['balance'] > 0));
        if ($promises === []) {
            return ['months' => 0, 'charges' => 0];
        }

        $estimatedCharges = 0;
        for ($month = 1; $month <= 600; $month++) {
            foreach ($promises as &$promise) {
                $charge = $month <= $promise['grace_months_remaining']
                    ? 0
                    : $this->monthlyCharge($promise);
                if ($promise['cap_remaining'] !== null) {
                    $promise['cap_remaining'] = max(0, $promise['cap_remaining'] - $charge);
                }
                $promise['charges_remaining'] = Money::addMinor($promise['charges_remaining'], $charge);
                $promise['balance'] = Money::addMinor($promise['principal_remaining'], $promise['charges_remaining']);
                $estimatedCharges = Money::addMinor($estimatedCharges, $charge);
            }
            unset($promise);

            $promises = $this->sortPromises($promises, $strategy);
            $remainingCapacity = $capacity;
            foreach ($promises as &$promise) {
                if ($remainingCapacity <= 0) {
                    break;
                }
                $paid = min($remainingCapacity, (int) $promise['balance']);
                $this->applyPayment($promise, $paid);
                $remainingCapacity -= $paid;
            }
            unset($promise);
            $promises = array_values(array_filter($promises, static fn (array $promise): bool => (int) $promise['balance'] > 0));
            if ($promises === []) {
                return ['months' => $month, 'charges' => $estimatedCharges];
            }
        }

        return ['months' => null, 'charges' => $estimatedCharges];
    }

    /** @param array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int} $promise */
    private function monthlyCharge(array $promise): int
    {
        $basis = (string) ($promise['basis'] ?? '');
        $annualRate = (string) $promise['annual_rate'];
        if (bccomp($annualRate, '0', 12) === 0 || $basis === 'fixed_total') {
            return 0;
        }

        $amount = match ($basis) {
            'flat' => (int) $promise['principal_remaining'] > 0 ? (int) $promise['original_principal'] : 0,
            'reducing_simple' => (int) $promise['principal_remaining'],
            default => 0,
        };
        if ($amount <= 0) {
            return 0;
        }

        $raw = bcdiv(bcmul((string) $amount, $annualRate, 12), '12', 12);

        $rounded = bcadd($raw, '0.5', 0);
        $cap = $promise['cap_remaining'];

        return $cap !== null && bccomp($rounded, (string) $cap, 0) > 0 ? $cap : Money::checkedMinor($rounded);
    }

    /** @param array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int} $promise */
    private function applyPayment(array &$promise, int $amount): void
    {
        if ($promise['allocation_order'] === 'principal_first') {
            $principalPaid = min($amount, (int) $promise['principal_remaining']);
            $promise['principal_remaining'] = (int) $promise['principal_remaining'] - $principalPaid;
            $promise['charges_remaining'] = max(0, (int) $promise['charges_remaining'] - ($amount - $principalPaid));
        } else {
            $chargesPaid = min($amount, (int) $promise['charges_remaining']);
            $promise['charges_remaining'] = (int) $promise['charges_remaining'] - $chargesPaid;
            $promise['principal_remaining'] = max(0, (int) $promise['principal_remaining'] - ($amount - $chargesPaid));
        }
        $promise['balance'] = Money::addMinor($promise['principal_remaining'], $promise['charges_remaining']);
    }

    /** @param list<array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int}> $promises
     * @return list<array{id: string, title: string, due_on: int, balance: int, principal_remaining: int, charges_remaining: int, original_principal: int, annual_rate: numeric-string, basis: string|null, allocation_order: string, cap_remaining: int|null, grace_months_remaining: int}>
     */
    private function sortPromises(array $promises, PlanStrategy $strategy): array
    {
        usort($promises, static function (array $left, array $right) use ($strategy): int {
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

        return $promises;
    }

    /** @return numeric-string */
    private function annualRate(Obligation $obligation): string
    {
        $terms = $obligation->chargeTerms;
        if ($terms === null || $terms->rate === null || $terms->basis === 'fixed_total' || $terms->kind === 'none') {
            return '0';
        }
        $multiplier = match ($terms->period) {
            'daily' => '365',
            'monthly' => '12',
            default => '1',
        };
        $rate = (string) $terms->rate;
        if (! is_numeric($rate)) {
            return '0';
        }

        return bcmul($rate, $multiplier, 12);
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
