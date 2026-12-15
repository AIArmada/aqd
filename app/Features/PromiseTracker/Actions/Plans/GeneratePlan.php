<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Plans;

use App\Features\PromiseTracker\Domain\Charges\AnnualRate;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Planning\PlanOrdering;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\RepaymentPlan;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class GeneratePlan
{
    public function __construct(
        private readonly ProfileAccess $profileAccess,
        private readonly OutstandingBalance $outstandingBalance,
        private readonly ActivityLogger $activityLogger,
        private readonly RecordVisibilityQuery $recordVisibilityQuery,
        private readonly PlanOrdering $planOrdering,
    ) {}

    public function handle(User $user, BudgetPeriod $period, PlanStrategy $strategy = PlanStrategy::DueDate): RepaymentPlan
    {
        $period->loadMissing('profile');
        if (! $this->profileAccess->can($user, $period->profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $period, $strategy): RepaymentPlan {
            $profile = FinancialProfile::query()->whereKey($period->profile_id)->lockForUpdate()->firstOrFail();
            $period = BudgetPeriod::query()->where('profile_id', $profile->getKey())->whereKey($period->getKey())->lockForUpdate()->firstOrFail();
            $period->setRelation('profile', $profile);
            if (! $this->profileAccess->can($user, $period->profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }

            $period->repaymentPlans()->generatedBy($user)->whereIn('status', [PlanStatus::Active->value, PlanStatus::Infeasible->value])->update(['status' => PlanStatus::Superseded]);
            $plan = $period->repaymentPlans()->create([
                'generated_by' => $user->getKey(),
                'status' => PlanStatus::Active,
                'strategy' => $strategy,
                'generated_at' => now(),
            ]);
            $capacity = $period->capacity();
            $visibleRecords = $this->recordVisibilityQuery->forProfile($period->profile, $user)
                ->where('is_archived', false)
                ->select('records.id');
            $candidates = Obligation::query()
                ->whereIn('record_id', $visibleRecords)
                ->where('subject_type', SubjectType::Money->value)
                ->where('status', ObligationStatus::Open->value)
                ->activeKind()
                ->with(['chargeTerms', 'moneySubject'])
                ->get();
            $balances = $this->outstandingBalance->forObligations($candidates);
            $scheduledPayables = $candidates->filter(static fn (Obligation $obligation): bool => $obligation->direction === Direction::Payable
                && ($balances[(string) $obligation->getKey()][$period->currency] ?? 0) > 0);
            $caps = $this->periodCaps(array_values($scheduledPayables->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())->all()), $period);
            $items = $candidates
                ->map(function (Obligation $obligation) use ($period, $balances, $caps, $strategy): array {
                    $signedBalance = $balances[(string) $obligation->getKey()][$period->currency] ?? 0;
                    $balance = $obligation->direction->forBalance($signedBalance) === Direction::Payable ? abs($signedBalance) : 0;
                    $originalDirection = $signedBalance > 0;
                    $minimum = $this->contractualMinimum($obligation, $balance, $originalDirection, $caps, $period);

                    return [
                        'obligation' => $obligation,
                        'balance' => $balance,
                        'cap' => $originalDirection ? min($balance, $caps[(string) $obligation->getKey()] ?? $balance) : $balance,
                        'minimum' => $minimum,
                        'due_on' => $originalDirection ? ($obligation->due_on?->getTimestamp() ?? PHP_INT_MAX) : PHP_INT_MAX,
                        'annual_rate' => $strategy === PlanStrategy::Avalanche && $originalDirection && $obligation->moneySubject?->currency === $period->currency ? $this->annualRate($obligation) : '0',
                    ];
                })
                ->filter(static fn (array $item): bool => $item['balance'] > 0 && $item['cap'] > 0)
                ->keyBy(static fn (array $item): string => (string) $item['obligation']->getKey());
            $orderedIds = $this->planOrdering->rank(array_values($items->map(static fn (array $item): array => [
                'obligation_id' => (string) $item['obligation']->getKey(),
                'balance_minor' => $item['balance'],
                'due_on' => $item['due_on'] === PHP_INT_MAX ? null : $item['due_on'],
                'annual_rate' => $item['annual_rate'],
            ])->all()), $strategy);
            $obligations = collect($orderedIds)->map(static fn (string $id): array => $items[$id]);

            $totalMinimums = 0;
            foreach ($obligations as $item) {
                $totalMinimums = Money::addMinor($totalMinimums, $item['minimum']);
            }
            $feasible = $totalMinimums <= $capacity;

            $allocations = [];
            foreach ($obligations as $item) {
                if ($capacity <= 0) {
                    break;
                }
                $forMinimum = min($capacity, $item['minimum']);
                $allocations[(string) $item['obligation']->getKey()] = $forMinimum;
                $capacity -= $forMinimum;
            }
            foreach ($obligations as $item) {
                if ($capacity <= 0) {
                    break;
                }
                $key = (string) $item['obligation']->getKey();
                $extra = min($capacity, $item['balance'] - ($allocations[$key] ?? 0), $item['cap'] - ($allocations[$key] ?? 0));
                if ($extra <= 0) {
                    continue;
                }
                $allocations[$key] = ($allocations[$key] ?? 0) + $extra;
                $capacity -= $extra;
            }
            foreach ($allocations as $obligationId => $planned) {
                if ($planned > 0) {
                    $plan->allocations()->create(['obligation_id' => $obligationId, 'planned_minor' => $planned]);
                }
            }
            if (! $feasible) {
                $plan->forceFill(['status' => PlanStatus::Infeasible])->save();
            }
            $this->activityLogger->record($period->profile, $user, $plan, 'repayment_plan_generated', after: [
                'plan_id' => $plan->getKey(),
                'capacity_minor' => $period->capacity(),
                'strategy' => $strategy->value,
                'contractual_minimums_minor' => $totalMinimums,
                'feasible' => $feasible,
            ]);

            return $plan->load('allocations');
        });
    }

    /**
     * Contractual amount due in this period: instalments due in the period
     * for scheduled obligations, otherwise the full balance when the
     * obligation's due date falls on or before the period end.
     *
     * @param  array<string, int>  $caps
     */
    private function contractualMinimum(Obligation $obligation, int $balance, bool $originalDirection, array $caps, BudgetPeriod $period): int
    {
        if (! $originalDirection || $balance <= 0) {
            return 0;
        }

        $id = (string) $obligation->getKey();
        if (array_key_exists($id, $caps)) {
            return min($balance, $caps[$id]);
        }

        if ($obligation->due_on !== null && $obligation->due_on->toDateString() <= $period->ends_on->toDateString()) {
            return $balance;
        }

        return 0;
    }

    /**
     * @param  list<string>  $obligationIds
     * @return array<string, int>
     */
    private function periodCaps(array $obligationIds, BudgetPeriod $period): array
    {
        $caps = [];
        $today = today($period->profile->timezone)->toDateString();

        foreach (array_chunk($obligationIds, 1000) as $ids) {
            $rows = DB::table('instalments')
                ->whereIn('obligation_id', $ids)
                ->where('currency', $period->currency)
                ->selectRaw('obligation_id, SUM(CASE WHEN paid_minor < amount_minor AND (due_on < ? OR (due_on BETWEEN ? AND ? AND due_on >= ?)) THEN amount_minor - paid_minor ELSE 0 END) AS period_cap', [
                    $today, $period->starts_on->toDateString(), $period->ends_on->toDateString(), $today,
                ])
                ->groupBy('obligation_id')
                ->get();

            foreach ($rows as $row) {
                $caps[(string) $row->obligation_id] = Money::checkedMinor((string) $row->period_cap);
            }
        }

        return $caps;
    }

    /** @return numeric-string */
    private function annualRate(Obligation $obligation): string
    {
        return AnnualRate::fromTerms($obligation->chargeTerms);
    }
}
