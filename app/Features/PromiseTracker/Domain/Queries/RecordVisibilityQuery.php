<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final class RecordVisibilityQuery
{
    /** @return Builder<Record> */
    public function forProfile(FinancialProfile $profile, User $user): Builder
    {
        return $this->forUser(Record::query()->where('records.profile_id', $profile->getKey()), $user);
    }

    /** @return Builder<Record> */
    public function forParty(Party $party, User $user): Builder
    {
        return $this->forUser(Record::query()
            ->where('records.profile_id', $party->profile_id)
            ->whereIn('records.profile_id', Party::query()->visibleTo($user)->whereKey($party->getKey())->select('profile_id'))
            ->where(fn (Builder $records): Builder => $records
                ->whereHas('partyLinks', fn (Builder $links): Builder => $links->where('party_id', $party->getKey()))
                ->orWhereHas('obligations.shares', fn (Builder $shares): Builder => $shares->where('party_id', $party->getKey()))), $user);
    }

    /** @return Builder<Record> */
    public function forDepartedCreator(FinancialProfile $profile, User $user): Builder
    {
        return Record::query()->where('records.profile_id', $profile->getKey())
            ->where('visibility', RecordVisibility::Private->value)
            ->where('created_by', $user->getKey())
            ->whereHas('profile', fn (Builder $profiles): Builder => $profiles
                ->whereIn('id', (new DepartedWorkspaceQuery)->forUser($user)->select('profile_id')));
    }

    /**
     * @param  Builder<Record>  $records
     * @return Builder<Record>
     */
    public function forUser(Builder $records, User $user): Builder
    {
        return $records
            ->whereIn('records.profile_id', app(ProfileAccess::class)->accessibleProfiles($user)->reorder()->select('id'))
            ->where(function (Builder $query) use ($user): void {
                $query->where('visibility', RecordVisibility::Shared->value)
                    ->orWhere('created_by', $user->getKey());
            });
    }

    /**
     * @param  Builder<Record>  $records
     * @param  list<string>  $recordIds
     * @return Builder<Record>
     */
    public function withinIds(Builder $records, array $recordIds): Builder
    {
        if ($recordIds === []) {
            return $records->whereRaw('1 = 0');
        }

        foreach ($recordIds as $recordId) {
            if (! Str::isUuid($recordId)) {
                return $records->whereRaw('1 = 0');
            }
        }

        return $records->whereRaw('records.id = ANY(CAST(? AS uuid[]))', ['{'.implode(',', $recordIds).'}']);
    }
}
