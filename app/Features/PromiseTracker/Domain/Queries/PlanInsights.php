<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Actionable plan insights from confirmed history and dated commitments.
 *
 * Every figure derives from visible confirmed movements or open dated
 * obligations in the period currency. Proposed movements are counted
 * separately and never mixed into paid or owed totals.
 */
final readonly class PlanInsights
{
    private const int UPCOMING_LIMIT = 5;

    private const int STALE_DAYS = 90;

    public function __construct(
        private RecordVisibilityQuery $recordVisibilityQuery,
        private OutstandingBalance $outstandingBalance,
    ) {}

    /**
     * @return array{
     *     currency: string,
     *     last_checked_on: string,
     *     principal_paid_minor: int,
     *     new_debts_minor: int,
     *     charges_minor: int,
     *     proposed_count: int,
     *     disputed_count: int,
     *     stale_count: int,
     *     upcoming: list<array{title: string, due_on: string, amount_minor: int, overdue: bool}>,
     * }
     */
    public function forPeriod(User $user, BudgetPeriod $period): array
    {
        $period->loadMissing('profile');
        $today = today($period->profile->timezone)->toDateString();
        $visibleRecords = $this->recordVisibilityQuery->forProfile($period->profile, $user)
            ->where('is_archived', false)
            ->select('records.id');
        $obligationIds = Obligation::query()->whereIn('record_id', $visibleRecords)->select('obligations.id');
        $from = $period->starts_on->toDateString();
        $to = $period->ends_on->toDateString();

        $movementTotals = [];
        foreach (['principal_paid', 'new_debts', 'charges'] as $kind) {
            $entries = match ($kind) {
                'principal_paid' => [MoneyEntry::Payment->value, MoneyEntry::Collection->value],
                'new_debts' => [MoneyEntry::OpeningBalance->value, MoneyEntry::Advance->value],
                default => [MoneyEntry::Charge->value, MoneyEntry::InterestCharge->value, MoneyEntry::ProfitCharge->value, MoneyEntry::Fee->value, MoneyEntry::Penalty->value],
            };
            $movementTotals[$kind] = Money::checkedMinor((string) MoneyMovement::query()
                ->whereIn('obligation_id', clone $obligationIds)
                ->where('currency', $period->currency)
                ->where('status', MovementStatus::Confirmed->value)
                ->whereIn('entry', $entries)
                ->whereBetween('occurred_on', [$from, $to])
                ->sum('amount_minor'));
        }

        $proposedCount = MoneyMovement::query()
            ->whereIn('obligation_id', clone $obligationIds)
            ->where('status', MovementStatus::Proposed->value)
            ->count();
        $disputedCount = Obligation::query()
            ->whereIn('record_id', clone $visibleRecords)
            ->where('status', ObligationStatus::Disputed->value)
            ->count();
        $staleCutoff = today($period->profile->timezone)->subDays(self::STALE_DAYS)->toDateString();
        $staleCount = Obligation::query()
            ->whereIn('record_id', clone $visibleRecords)
            ->where('subject_type', SubjectType::Money->value)
            ->where('status', ObligationStatus::Open->value)
            ->activeKind()
            ->whereNotExists(function (QueryBuilder $movements) use ($staleCutoff): void {
                $movements->selectRaw('1')->from('money_movements')
                    ->whereColumn('money_movements.obligation_id', 'obligations.id')
                    ->where('money_movements.status', MovementStatus::Confirmed->value)
                    ->where('money_movements.occurred_on', '>=', $staleCutoff);
            })
            ->count();

        return [
            'currency' => $period->currency,
            'last_checked_on' => $today,
            'principal_paid_minor' => $movementTotals['principal_paid'],
            'new_debts_minor' => $movementTotals['new_debts'],
            'charges_minor' => $movementTotals['charges'],
            'proposed_count' => (int) $proposedCount,
            'disputed_count' => (int) $disputedCount,
            'stale_count' => (int) $staleCount,
            'upcoming' => $this->upcoming($user, $period, $today),
        ];
    }

    /** @return list<array{title: string, due_on: string, amount_minor: int, overdue: bool}> */
    private function upcoming(User $user, BudgetPeriod $period, string $today): array
    {
        $visibleRecords = $this->recordVisibilityQuery->forProfile($period->profile, $user)
            ->where('is_archived', false)
            ->select('records.id');
        $openObligations = Obligation::query()
            ->whereIn('record_id', $visibleRecords)
            ->where('subject_type', SubjectType::Money->value)
            ->where('status', ObligationStatus::Open->value)
            ->activeKind();

        $upcoming = [];
        $instalments = Instalment::query()
            ->whereIn('obligation_id', (clone $openObligations)->select('obligations.id'))
            ->where('currency', $period->currency)
            ->whereColumn('paid_minor', '<', 'amount_minor')
            ->with('obligation:id,title')
            ->orderBy('due_on')
            ->orderBy('id')
            ->limit(self::UPCOMING_LIMIT)
            ->get();
        foreach ($instalments as $instalment) {
            $upcoming[] = [
                'title' => (string) $instalment->obligation->title,
                'due_on' => $instalment->due_on->toDateString(),
                'amount_minor' => $instalment->amount_minor - $instalment->paid_minor,
                'overdue' => $instalment->due_on->toDateString() < $today,
            ];
        }

        $remaining = self::UPCOMING_LIMIT - count($upcoming);
        if ($remaining > 0) {
            $obligations = (clone $openObligations)
                ->whereDoesntHave('instalments')
                ->whereNotNull('due_on')
                ->orderBy('due_on')
                ->orderBy('id')
                ->limit($remaining + 10)
                ->get(['id', 'title', 'due_on']);
            $balances = $this->outstandingBalance->forObligations($obligations);
            foreach ($obligations as $obligation) {
                if (count($upcoming) >= self::UPCOMING_LIMIT) {
                    break;
                }
                $balance = $balances[(string) $obligation->getKey()][$period->currency] ?? 0;
                $dueOn = $obligation->due_on;
                if ($balance === 0 || $dueOn === null) {
                    continue;
                }
                $upcoming[] = [
                    'title' => (string) $obligation->title,
                    'due_on' => $dueOn->toDateString(),
                    'amount_minor' => abs($balance),
                    'overdue' => $dueOn->toDateString() < $today,
                ];
            }
        }

        usort($upcoming, static fn (array $left, array $right): int => [$left['due_on'], $left['title']] <=> [$right['due_on'], $right['title']]);

        return array_slice($upcoming, 0, self::UPCOMING_LIMIT);
    }
}
