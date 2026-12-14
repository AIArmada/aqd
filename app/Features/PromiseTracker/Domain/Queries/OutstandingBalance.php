<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Models\Obligation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class OutstandingBalance
{
    /** @var array<string, array<string, int>> */
    private array $cache = [];

    public function __construct(private readonly MoneyBalanceQuery $moneyBalanceQuery) {}

    /** @return array<string, int> */
    public function forObligation(Obligation $obligation): array
    {
        $key = (string) $obligation->getKey();

        if (DB::transactionLevel() > 0) {
            $this->forget($obligation);

            return $this->moneyBalanceQuery->forObligation($obligation);
        }

        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        return $this->cache[$key] = $this->moneyBalanceQuery->forObligation($obligation);
    }

    public function forget(Obligation $obligation): void
    {
        unset($this->cache[(string) $obligation->getKey()]);
    }

    /**
     * @param  Collection<int, Obligation>  $obligations
     * @return array<string, array<string, int>>
     */
    public function forObligations(Collection $obligations): array
    {
        $keys = $obligations->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())->unique()->values()->all();
        if (DB::transactionLevel() > 0) {
            foreach ($keys as $key) {
                unset($this->cache[$key]);
            }

            return $this->moneyBalanceQuery->forObligations(array_values($keys));
        }
        $missing = array_values(array_filter($keys, fn (string $key): bool => ! array_key_exists($key, $this->cache)));

        foreach ($this->moneyBalanceQuery->forObligations($missing) as $key => $balance) {
            $this->cache[$key] = $balance;
        }

        $balances = [];
        foreach ($keys as $key) {
            $balances[$key] = $this->cache[$key];
        }

        return $balances;
    }
}
