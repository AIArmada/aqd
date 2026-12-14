<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Parties;

use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PartyWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class RemovePartyContact
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly PartyWriteLock $partyWriteLock) {}

    public function handle(User $user, PartyContact $contact): void
    {
        $contact->loadMissing('party.profile');
        Gate::forUser($user)->authorize('manageContacts', $contact->party);

        DB::transaction(function () use ($user, $contact): void {
            $party = $this->partyWriteLock->party($contact->party);
            Gate::forUser($user)->authorize('manageContacts', $party);
            $locked = PartyContact::query()->whereKey($contact->getKey())->where('party_id', $party->getKey())->lockForUpdate()->firstOrFail();
            $party->loadMissing('profile');
            $locked->setRelation('party', $party);
            $this->activityLogger->record($locked->party->profile, $user, $locked, 'party_contact_removed');
            $locked->delete();
        });
    }
}
