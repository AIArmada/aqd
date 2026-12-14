<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

final class PartyWriteLock
{
    public function party(Party $party): Party
    {
        return $this->parties($party, [(string) $party->getKey()])->firstOrFail();
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Party>
     */
    public function parties(Party $anchor, array $ids): Collection
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Party writes require an active transaction.');
        }

        FinancialProfile::query()->whereKey($anchor->profile_id)->lockForUpdate()->firstOrFail();

        return Party::query()->where('profile_id', $anchor->profile_id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
    }
}
