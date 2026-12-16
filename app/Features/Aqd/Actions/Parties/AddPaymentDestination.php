<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Parties;

use App\Features\Aqd\Actions\Parties\Data\PaymentDestinationData;
use App\Features\Aqd\Models\Party;
use App\Features\Aqd\Models\PaymentDestination;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ActivityLogger;
use App\Features\Aqd\Persistence\PartyWriteLock;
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
                'attested_by' => null,
                'attested_at' => null,
                'created_by' => $user->getKey(),
            ]);
            $lockedParty->loadMissing('profile');
            $this->activityLogger->record($lockedParty->profile, $user, $destination, 'payment_destination_added');

            return $destination->refresh();
        });
    }
}
