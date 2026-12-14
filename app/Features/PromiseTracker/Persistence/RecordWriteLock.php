<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

final class RecordWriteLock
{
    /**
     * @param  list<string>  $recordIds
     * @return Collection<int, Record>
     */
    public function records(array $recordIds): Collection
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Record write locks require an owning transaction.');
        }

        $profileIds = Record::query()->whereIn('id', $recordIds)->pluck('profile_id')->unique()->values()->all();
        FinancialProfile::query()->whereIn('id', $profileIds)->orderBy('id')->lockForUpdate()->pluck('id');

        $records = Record::query()
            ->whereIn('id', $recordIds)
            ->whereIn('profile_id', $profileIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        abort_unless($records->count() === count(array_unique($recordIds)), 404);

        return $records;
    }

    public function record(string $recordId): Record
    {
        $record = $this->records([$recordId])->first();
        abort_unless($record instanceof Record, 404);

        return $record;
    }

    public function obligation(Obligation $obligation): Obligation
    {
        $record = $this->record((string) $obligation->record_id);

        return Obligation::query()
            ->where('record_id', $record->getKey())
            ->whereKey($obligation->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }
}
