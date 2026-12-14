<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Parties;

use App\Features\PromiseTracker\Actions\Parties\Data\PaymentDestinationData;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PaymentDestination;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PartyWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class AddPaymentDestination
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly PartyWriteLock $partyWriteLock) {}

    public function handle(User $user, Party $party, PaymentDestinationData $data): PaymentDestination
    {
        Gate::forUser($user)->authorize('managePaymentDestinations', $party);

        return DB::transaction(function () use ($user, $party, $data): PaymentDestination {
            $lockedParty = $this->partyWriteLock->party($party);
            Gate::forUser($user)->authorize('managePaymentDestinations', $lockedParty);
            $destination = PaymentDestination::query()->create([
                'party_id' => $lockedParty->getKey(),
                'kind' => $data->kind,
                'label' => $data->label,
                'details_encrypted' => $data->details,
                'is_verified' => false,
                'verified_by' => null,
                'verified_at' => null,
                'created_by' => $user->getKey(),
            ]);
            $lockedParty->loadMissing('profile');
            $this->activityLogger->record($lockedParty->profile, $user, $destination, 'payment_destination_added');

            return $destination->refresh();
        });
    }
}
