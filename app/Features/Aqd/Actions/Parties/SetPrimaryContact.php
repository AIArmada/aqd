<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Parties;

use App\Features\Aqd\Models\PartyContact;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ActivityLogger;
use App\Features\Aqd\Persistence\PartyWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class SetPrimaryContact
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly PartyWriteLock $partyWriteLock) {}

    public function handle(User $user, PartyContact $contact): PartyContact
    {
        $contact->loadMissing('party.profile');
        Gate::forUser($user)->authorize('manageContacts', $contact->party);

        return DB::transaction(function () use ($user, $contact): PartyContact {
            $party = $this->partyWriteLock->party($contact->party);
            Gate::forUser($user)->authorize('manageContacts', $party);
            $locked = PartyContact::query()
                ->whereKey($contact->getKey())
                ->where('party_id', $party->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $party->contacts()->where('id', '<>', $locked->getKey())->update(['is_primary' => false]);
            $locked->forceFill(['is_primary' => true])->save();
            $party->loadMissing('profile');
            $this->activityLogger->record($party->profile, $user, $locked, 'party_contact_primary_set');

            return $locked->refresh();
        });
    }
}
