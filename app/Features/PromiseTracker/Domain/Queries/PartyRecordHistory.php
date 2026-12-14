<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\User;

final readonly class PartyRecordHistory
{
    private const int LIMIT = 20;

    public function __construct(private RecordVisibilityQuery $visibility) {}

    /** @return list<MoneyMovement|QuantityReturn> */
    public function forParty(Party $party, User $viewer): array
    {
        $records = $this->visibility->forParty($party, $viewer)->select('records.id');
        $obligations = Obligation::query()->whereIn('record_id', $records)->select('obligations.id');
        $movements = MoneyMovement::query()->whereIn('obligation_id', clone $obligations)
            ->with('obligation.record')
            ->latest('occurred_on')
            ->latest('id')
            ->limit(self::LIMIT)
            ->get();
        $returns = QuantityReturn::query()->whereIn('obligation_id', clone $obligations)
            ->with(['obligation.record', 'obligation.quantitySubject'])
            ->latest('occurred_on')
            ->latest('id')
            ->limit(self::LIMIT)
            ->get();
        $entries = [...$movements->all(), ...$returns->all()];
        usort($entries, static fn (MoneyMovement|QuantityReturn $left, MoneyMovement|QuantityReturn $right): int => $right->occurred_on->toDateString() <=> $left->occurred_on->toDateString()
            ?: strcmp((string) $right->getKey(), (string) $left->getKey()));

        return array_slice($entries, 0, self::LIMIT);
    }
}
