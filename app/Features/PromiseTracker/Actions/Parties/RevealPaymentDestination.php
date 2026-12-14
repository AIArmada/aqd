<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Parties;

use App\Features\PromiseTracker\Models\PaymentDestination;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PartyWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class RevealPaymentDestination
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly PartyWriteLock $partyWriteLock) {}

    public function handle(User $user, PaymentDestination $destination): string
    {
        $destination->loadMissing('party.profile');
        Gate::forUser($user)->authorize('revealPaymentDestination', $destination->party);

        return DB::transaction(function () use ($user, $destination): string {
            $party = $this->partyWriteLock->party($destination->party);
            Gate::forUser($user)->authorize('revealPaymentDestination', $party);
            $locked = PaymentDestination::query()->whereKey($destination->getKey())->where('party_id', $party->getKey())->lockForUpdate()->firstOrFail();
            $party->loadMissing('profile');
            $locked->setRelation('party', $party);
            $this->activityLogger->record($party->profile, $user, $locked, 'payment_destination_revealed');

            return (string) $locked->details_encrypted;
        });
    }
}
