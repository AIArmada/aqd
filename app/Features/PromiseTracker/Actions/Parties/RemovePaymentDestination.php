<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Parties;

use App\Features\PromiseTracker\Models\PaymentDestination;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PartyWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class RemovePaymentDestination
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly PartyWriteLock $partyWriteLock) {}

    public function handle(User $user, PaymentDestination $destination): void
    {
        $destination->loadMissing('party.profile');
        Gate::forUser($user)->authorize('managePaymentDestinations', $destination->party);

        DB::transaction(function () use ($user, $destination): void {
            $party = $this->partyWriteLock->party($destination->party);
            Gate::forUser($user)->authorize('managePaymentDestinations', $party);
            $locked = PaymentDestination::query()->whereKey($destination->getKey())->where('party_id', $party->getKey())->lockForUpdate()->firstOrFail();
            $party->loadMissing('profile');
            $locked->setRelation('party', $party);
            $this->activityLogger->record($locked->party->profile, $user, $locked, 'payment_destination_removed');
            $locked->delete();
        });
    }
}
