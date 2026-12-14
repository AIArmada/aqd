<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Parties;

use App\Features\PromiseTracker\Models\PartyRelationship;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PartyWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class RemovePartyRelationship
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly PartyWriteLock $partyWriteLock) {}

    public function handle(User $user, PartyRelationship $relationship): void
    {
        $relationship->loadMissing('fromParty.profile');
        Gate::forUser($user)->authorize('manageRelationships', $relationship->fromParty);

        DB::transaction(function () use ($user, $relationship): void {
            $party = $this->partyWriteLock->party($relationship->fromParty);
            Gate::forUser($user)->authorize('manageRelationships', $party);
            $locked = PartyRelationship::query()->whereKey($relationship->getKey())->where('from_party_id', $party->getKey())->lockForUpdate()->firstOrFail();
            $party->loadMissing('profile');
            $locked->setRelation('fromParty', $party);
            $this->activityLogger->record($locked->fromParty->profile, $user, $locked, 'party_relationship_removed');
            $locked->delete();
        });
    }
}
