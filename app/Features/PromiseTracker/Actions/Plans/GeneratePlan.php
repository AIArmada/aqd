<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Plans;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\RepaymentPlan;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class GeneratePlan
{
    public function __construct(
        private readonly ProfileAccess $profileAccess,
        private readonly OutstandingBalance $outstandingBalance,
        private readonly ActivityLogger $activityLogger,
        private readonly RecordVisibilityQuery $recordVisibilityQuery,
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

            $period->repaymentPlans()->generatedBy($user)->where('status', PlanStatus::Active->value)->update(['status' => PlanStatus::Superseded]);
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
                ->with(['chargeTerms', 'moneySubject'])
                ->get();
            $balances = $this->outstandingBalance->forObligations($candidates);
            $scheduledPayables = $candidates->filter(static fn (Obligation $obligation): bool => $obligation->direction === Direction::Payable
                && ($balances[(string) $obligation->getKey()][$period->currency] ?? 0) > 0);
            $caps = $this->periodCaps(array_values($scheduledPayables->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())->all()), $period);
            $obligations = $candidates
                ->map(function (Obligation $obligation) use ($period, $balances, $caps, $strategy): array {
                    $signedBalance = $balances[(string) $obligation->getKey()][$period->currency] ?? 0;
                    $balance = $obligation->direction->forBalance($signedBalance) === Direction::Payable ? abs($signedBalance) : 0;
                    $originalDirection = $signedBalance > 0;

                    return [
                        'obligation' => $obligation,
                        'balance' => $balance,
                        'cap' => $originalDirection ? min($balance, $caps[(string) $obligation->getKey()] ?? $balance) : $balance,
                        'due_on' => $originalDirection ? ($obligation->due_on?->getTimestamp() ?? PHP_INT_MAX) : PHP_INT_MAX,
                        'annual_rate' => BigDecimal::of($strategy === PlanStrategy::Avalanche && $originalDirection && $obligation->moneySubject?->currency === $period->currency ? $this->annualRate($obligation) : '0'),
                    ];
                })
                ->filter(static fn (array $item): bool => $item['balance'] > 0 && $item['cap'] > 0)
                ->sort(function (array $left, array $right) use ($strategy): int {
                    $comparison = match ($strategy) {
                        PlanStrategy::Snowball => $left['balance'] <=> $right['balance'],
                        PlanStrategy::Avalanche => $right['annual_rate']->compareTo($left['annual_rate']),
                        PlanStrategy::DueDate => 0,
                    };
                    if ($comparison !== 0) {
                        return $comparison;
                    }

                    return $left['due_on'] <=> $right['due_on']
                        ?: ($strategy === PlanStrategy::DueDate ? $right['balance'] <=> $left['balance'] : 0)
                        ?: $left['obligation']->getKey() <=> $right['obligation']->getKey();
                });

            foreach ($obligations as $item) {
                if ($capacity <= 0) {
                    break;
                }
                $planned = min($capacity, $item['balance'], $item['cap']);
                $plan->allocations()->create(['obligation_id' => $item['obligation']->getKey(), 'planned_minor' => $planned]);
                $capacity -= $planned;
            }
            $this->activityLogger->record($period->profile, $user, $plan, 'repayment_plan_generated', after: [
                'plan_id' => $plan->getKey(),
                'capacity_minor' => $period->capacity(),
                'strategy' => $strategy->value,
            ]);

            return $plan->load('allocations');
        });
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
}
