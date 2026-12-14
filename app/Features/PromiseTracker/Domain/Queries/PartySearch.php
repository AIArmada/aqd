<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class PartySearch
{
    /** @return Collection<int, Party> */
    public function forProfile(FinancialProfile $profile, string $term, ?string $privateOwnerId, ?string $exceptPartyId = null): Collection
    {
        $term = StringNormalizer::trimmed($term);
        if ($term === '') {
            return new Collection;
        }

        return $profile->parties()->inNamespace($privateOwnerId)
            ->select(['id', 'profile_id', 'private_owner_id', 'display_name', 'kind', 'status'])
            ->where('status', PartyStatus::Active->value)
            ->when($exceptPartyId !== null, fn (Builder $query): Builder => $query->where('id', '<>', $exceptPartyId))
            ->where(function (Builder $query) use ($term): void {
                $query->whereRaw('strpos(lower(display_name), lower(?)) > 0', [$term]);
            })
            ->orderBy('display_name')
            ->limit(6)
            ->get();
    }
}
