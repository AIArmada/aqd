<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\PlanAllocation;
use App\Features\PromiseTracker\Models\RepaymentPlan;
use Illuminate\Support\Facades\DB;

final class PlanProgress
{
    /** @return array<string, array{planned_minor: int, paid_minor: int}> */
    public function forPlan(RepaymentPlan $plan): array
    {
        $plan->loadMissing('budgetPeriod', 'allocations.obligation');
        $period = $plan->budgetPeriod;
        $obligationIds = $plan->allocations
            ->map(static fn (PlanAllocation $allocation): string => (string) $allocation->obligation->getKey())
            ->unique()
            ->values()
            ->all();
        $paidByObligation = [];

        foreach (array_chunk($obligationIds, 1000) as $ids) {
            $rows = DB::table('money_movements')
                ->whereIn('obligation_id', $ids)
                ->where('currency', $period->currency)
                ->whereIn('entry', [MoneyEntry::Payment->value, MoneyEntry::Collection->value])
                ->where('status', MovementStatus::Confirmed->value)
                ->whereBetween('occurred_on', [$period->starts_on->toDateString(), $period->ends_on->toDateString()])
                ->selectRaw('obligation_id, entry, SUM(amount_minor) AS paid_minor')
                ->groupBy('obligation_id', 'entry')
                ->get();

            foreach ($rows as $row) {
                $paidByObligation[(string) $row->obligation_id][(string) $row->entry] = Money::checkedMinor((string) $row->paid_minor);
            }
        }

        $progress = [];
        foreach ($plan->allocations as $allocation) {
            $obligation = $allocation->obligation;
            $entry = $obligation->direction === Direction::Payable ? MoneyEntry::Payment : MoneyEntry::Collection;
            $paid = $paidByObligation[(string) $obligation->getKey()][$entry->value] ?? 0;
            $progress[$allocation->getKey()] = ['planned_minor' => $allocation->planned_minor, 'paid_minor' => (int) $paid];
        }

        return $progress;
    }
}
