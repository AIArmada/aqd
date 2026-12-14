<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Money\MoneyRangeException;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class MoneyBalanceQuery
{
    private const string BALANCE_EXPRESSION = <<<'SQL'
        SUM(CASE
            WHEN money_movements.entry IN ('opening_balance', 'advance', 'charge', 'interest_charge', 'profit_charge', 'fee', 'penalty', 'adjustment_up')
                THEN money_movements.amount_minor
            WHEN money_movements.entry = 'adjustment_down'
                THEN -money_movements.amount_minor
            WHEN money_movements.entry = 'payment' AND obligations.direction = 'payable'
                THEN -money_movements.amount_minor
            WHEN money_movements.entry = 'payment' AND obligations.direction = 'receivable'
                THEN money_movements.amount_minor
            WHEN money_movements.entry = 'collection' AND obligations.direction = 'receivable'
                THEN -money_movements.amount_minor
            WHEN money_movements.entry = 'collection' AND obligations.direction = 'payable'
                THEN money_movements.amount_minor
            WHEN money_movements.entry IN ('forgiveness', 'write_off', 'offset')
                THEN COALESCE(NULLIF(money_movements.calculation->>'signed_effect', '')::integer, -1) * money_movements.amount_minor
            ELSE 0
        END)
        SQL;

    public function __construct(private RecordVisibilityQuery $recordVisibilityQuery) {}

    /** @return array<string, int> */
    public function forObligation(Obligation $obligation): array
    {
        return $this->forObligations([(string) $obligation->getKey()])[(string) $obligation->getKey()] ?? [];
    }

    /**
     * @param  list<string>  $obligationIds
     * @return array<string, array<string, int>>
     */
    public function forObligations(array $obligationIds): array
    {
        $balances = array_fill_keys($obligationIds, []);

        foreach (array_chunk(array_keys($balances), 1000) as $ids) {
            $rows = DB::table('money_movements')
                ->join('obligations', 'obligations.id', '=', 'money_movements.obligation_id')
                ->whereIn('money_movements.obligation_id', $ids)
                ->where('money_movements.status', MovementStatus::Confirmed->value)
                ->selectRaw('money_movements.obligation_id, money_movements.currency, '.self::BALANCE_EXPRESSION.' AS balance')
                ->groupBy('money_movements.obligation_id', 'money_movements.currency')
                ->get();

            foreach ($rows as $row) {
                try {
                    $balances[(string) $row->obligation_id][(string) $row->currency] = Money::checkedMinor((string) $row->balance);
                } catch (MoneyRangeException) {
                    throw ValidationException::withMessages(['amount' => __('promises.money_range_exceeded')]);
                }
            }
        }

        return $balances;
    }

    /** @return Collection<int, \stdClass> */
    public function forProfile(FinancialProfile $profile, User $viewer): Collection
    {
        return $this->profileBalances($profile, $viewer)->get();
    }

    /**
     * @param  list<string>|null  $recordIds
     * @return Collection<int, \stdClass>
     */
    public function totalsForProfile(FinancialProfile $profile, User $viewer, ?array $recordIds = null): Collection
    {
        $visibleRecords = $this->recordVisibilityQuery->forProfile($profile, $viewer)->select('records.id');
        if ($recordIds !== null) {
            $this->recordVisibilityQuery->withinIds($visibleRecords, $recordIds);
        }

        return $this->totalsForRecords($profile, $visibleRecords);
    }

    /**
     * @param  EloquentBuilder<Record>  $visibleRecords
     * @return Collection<int, \stdClass>
     */
    public function totalsForRecords(FinancialProfile $profile, EloquentBuilder $visibleRecords): Collection
    {
        return $this->aggregateBalances($profile, $visibleRecords, false)->get();
    }

    /**
     * @param  EloquentBuilder<Record>  $visibleRecords
     * @return Collection<int, \stdClass>
     */
    public function totalsByStatusForRecords(FinancialProfile $profile, EloquentBuilder $visibleRecords): Collection
    {
        return $this->aggregateBalances($profile, $visibleRecords, true)->get();
    }

    /** @param EloquentBuilder<Record> $visibleRecords */
    private function aggregateBalances(FinancialProfile $profile, EloquentBuilder $visibleRecords, bool $byStatus): Builder
    {
        $query = DB::query()
            ->fromSub($this->balancesForRecords($profile, $visibleRecords, $byStatus), 'balances')
            ->where('balance', '!=', 0)
            ->selectRaw("currency, CASE WHEN (direction = 'payable' AND balance > 0) OR (direction = 'receivable' AND balance < 0) THEN 'to_pay' ELSE 'to_receive' END AS bucket, SUM(ABS(balance)) AS total")
            ->groupBy('currency', 'bucket');

        if ($byStatus) {
            $query->addSelect('status')->groupBy('status');
        }

        return $query->orderBy('currency');
    }

    /** @param list<string>|null $recordIds */
    private function profileBalances(FinancialProfile $profile, User $viewer, ?array $recordIds = null): Builder
    {
        $visibleRecordIds = $this->recordVisibilityQuery
            ->forProfile($profile, $viewer)
            ->select('records.id');
        if ($recordIds !== null) {
            $this->recordVisibilityQuery->withinIds($visibleRecordIds, $recordIds);
        }

        return $this->balancesForRecords($profile, $visibleRecordIds);
    }

    /** @param EloquentBuilder<Record> $visibleRecordIds */
    private function balancesForRecords(FinancialProfile $profile, EloquentBuilder $visibleRecordIds, bool $byStatus = false): Builder
    {
        $query = DB::table('money_movements')
            ->join('obligations', 'obligations.id', '=', 'money_movements.obligation_id')
            ->join('records', 'records.id', '=', 'obligations.record_id')
            ->where('records.profile_id', $profile->getKey())
            ->where('records.is_archived', false)
            ->whereIn('records.id', $visibleRecordIds)
            ->where('money_movements.status', MovementStatus::Confirmed->value)
            ->selectRaw(
                'obligations.id, obligations.direction, money_movements.currency, '.self::BALANCE_EXPRESSION.' AS balance',
            )
            ->groupBy('obligations.id', 'obligations.direction', 'money_movements.currency');

        if ($byStatus) {
            $query->addSelect('obligations.status')->groupBy('obligations.status');
        }

        return $query;
    }
}
