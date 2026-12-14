<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Parties;

use App\Features\PromiseTracker\Models\PaymentDestination;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PartyWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class VerifyPaymentDestination
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly PartyWriteLock $partyWriteLock) {}

    public function handle(User $user, PaymentDestination $destination): PaymentDestination
    {
        $destination->loadMissing('party.profile');
        Gate::forUser($user)->authorize('managePaymentDestinations', $destination->party);

        return DB::transaction(function () use ($user, $destination): PaymentDestination {
            $party = $this->partyWriteLock->party($destination->party);
            Gate::forUser($user)->authorize('managePaymentDestinations', $party);
            $locked = PaymentDestination::query()->whereKey($destination->getKey())->where('party_id', $party->getKey())->lockForUpdate()->firstOrFail();
            $party->loadMissing('profile');
            $locked->setRelation('party', $party);
            $locked->forceFill([
                'is_verified' => true,
                'verified_by' => $user->getKey(),
                'verified_at' => now(),
            ])->save();
            $this->activityLogger->record($locked->party->profile, $user, $locked, 'payment_destination_verified');

            return $locked->refresh();
        });
    }
}
