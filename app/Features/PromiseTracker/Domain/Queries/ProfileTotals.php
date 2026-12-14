<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final readonly class ProfileTotals
{
    public function __construct(private MoneyBalanceQuery $moneyBalanceQuery) {}

    /**
     * @param  list<string>|null  $recordIds
     * @return array{to_pay: array<string, int>, to_receive: array<string, int>}
     */
    public function forProfile(FinancialProfile $profile, User $viewer, ?array $recordIds = null): array
    {
        return $this->summarize($this->moneyBalanceQuery->totalsForProfile($profile, $viewer, $recordIds));
    }

    /**
     * @param  Builder<Record>  $records
     * @return array{to_pay: array<string, int>, to_receive: array<string, int>}
     */
    public function forRecords(FinancialProfile $profile, Builder $records): array
    {
        return $this->summarize($this->moneyBalanceQuery->totalsForRecords($profile, $records));
    }

    /**
     * @param  Builder<Record>  $records
     * @return array{all: array{to_pay: array<string, int>, to_receive: array<string, int>}, disputed: array{to_pay: array<string, int>, to_receive: array<string, int>}, paused: array{to_pay: array<string, int>, to_receive: array<string, int>}}
     */
    public function forRecordsWithStatus(FinancialProfile $profile, Builder $records): array
    {
        $rows = $this->moneyBalanceQuery->totalsByStatusForRecords($profile, $records);

        return [
            'all' => $this->summarize($rows),
            'disputed' => $this->summarize($rows->where('status', ObligationStatus::Disputed->value)),
            'paused' => $this->summarize($rows->where('status', ObligationStatus::Paused->value)),
        ];
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @return array{to_pay: array<string, int>, to_receive: array<string, int>}
     */
    private function summarize(Collection $rows): array
    {
        /** @var array{to_pay: array<string, int>, to_receive: array<string, int>} $totals */
        $totals = ['to_pay' => [], 'to_receive' => []];

        foreach ($rows as $row) {
            $bucket = $row->bucket === 'to_pay' ? 'to_pay' : 'to_receive';
            $currency = StringNormalizer::uppercase((string) $row->currency);
            $totals[$bucket][$currency] = Money::addMinor($totals[$bucket][$currency] ?? 0, Money::checkedMinor((string) $row->total));
        }

        return [
            'to_pay' => $totals['to_pay'],
            'to_receive' => $totals['to_receive'],
        ];
    }
}
