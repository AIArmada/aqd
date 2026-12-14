<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Records;

use App\Features\PromiseTracker\Actions\Data\RecordGuarantorData;
use App\Features\PromiseTracker\Actions\Data\ResolveCounterpartyData;
use App\Features\PromiseTracker\Actions\Parties\ResolveCounterparty;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordParty;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class AddRecordGuarantor
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly ResolveCounterparty $resolveCounterparty, private readonly RecordWriteLock $writeLock) {}

    public function handle(User $user, Record $record, RecordGuarantorData $data): RecordParty
    {
        return DB::transaction(function () use ($user, $record, $data): RecordParty {
            $record = $this->writeLock->record((string) $record->getKey());
            $record->loadMissing('profile');
            Gate::forUser($user)->authorize('update', $record);

            $privateOwnerId = $record->visibility->partyOwnerId($user->getKey());
            if ($data->partyId !== null) {
                $party = Party::query()->inNamespace($privateOwnerId)
                    ->whereKey($data->partyId)
                    ->where('profile_id', $record->profile_id)
                    ->where('status', PartyStatus::Active->value)
                    ->first();
                if (! $party instanceof Party) {
                    throw ValidationException::withMessages(['partyId' => 'Choose an active party from this profile.']);
                }
            } else {
                $party = $this->resolveCounterparty->handle($record->profile, ResolveCounterpartyData::fromInput([
                    'name' => $data->partyName,
                    'kind' => PartyKind::Individual->value,
                ]), $privateOwnerId);
            }

            $existing = RecordParty::query()
                ->where('record_id', $record->getKey())
                ->where('party_id', $party->getKey())
                ->where('role', PartyRole::Guarantor->value)
                ->exists();
            if ($existing) {
                throw ValidationException::withMessages(['partyId' => 'This party is already listed as a guarantor.']);
            }

            $link = $record->partyLinks()->create([
                'party_id' => $party->getKey(),
                'role' => PartyRole::Guarantor,
                'is_primary' => false,
            ]);

            $this->activityLogger->record(
                $record->profile,
                $user,
                $link,
                'record_guarantor_added',
                after: ['party_id' => $party->getKey(), 'party_name' => $party->display_name],
            );

            return $link->load('party');
        });
    }
}
