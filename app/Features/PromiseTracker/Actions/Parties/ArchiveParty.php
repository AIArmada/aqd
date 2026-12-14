<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Parties;

use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PartyWriteLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class ArchiveParty
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly PartyWriteLock $partyWriteLock,
        private readonly RecordVisibilityQuery $recordVisibilityQuery,
    ) {}

    public function handle(User $user, Party $party): Party
    {
        $party->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $party);

        return DB::transaction(function () use ($user, $party): Party {
            $locked = $this->partyWriteLock->party($party);
            $locked->loadMissing('profile');
            Gate::forUser($user)->authorize('update', $locked);
            $hasOpenObligation = $this->recordVisibilityQuery->forProfile($locked->profile, $user)
                ->where(fn (Builder $records): Builder => $records
                    ->where(fn (Builder $linked): Builder => $linked
                        ->whereHas('partyLinks', fn (Builder $query): Builder => $query->where('party_id', $locked->getKey()))
                        ->whereHas('obligations', fn (Builder $query): Builder => $query->where('status', '!=', ObligationStatus::Settled->value)))
                    ->orWhereHas('obligations', fn (Builder $query): Builder => $query
                        ->where('status', '!=', ObligationStatus::Settled->value)
                        ->whereHas('shares', fn (Builder $shares): Builder => $shares->where('party_id', $locked->getKey()))))
                ->exists();

            if ($hasOpenObligation) {
                throw ValidationException::withMessages(['party' => 'A person with open promises cannot be archived.']);
            }

            $locked->forceFill(['status' => PartyStatus::Archived])->save();
            $this->activityLogger->record($locked->profile, $user, $locked, 'party_archived', before: ['status' => PartyStatus::Active->value], after: ['status' => PartyStatus::Archived->value]);

            return $locked->refresh();
        });
    }
}
