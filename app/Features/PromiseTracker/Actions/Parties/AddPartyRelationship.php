<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Parties;

use App\Features\PromiseTracker\Actions\Parties\Data\PartyRelationshipData;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyRelationship;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PartyWriteLock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class AddPartyRelationship
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly PartyWriteLock $partyWriteLock) {}

    public function handle(User $user, Party $fromParty, PartyRelationshipData $data): PartyRelationship
    {
        $fromParty->loadMissing('profile');
        Gate::forUser($user)->authorize('manageRelationships', $fromParty);

        if ($fromParty->getKey() === $data->toPartyId) {
            throw ValidationException::withMessages(['relationship' => 'A person cannot be linked to themselves.']);
        }

        $toParty = $fromParty->profile->parties()->inNamespace($fromParty->private_owner_id)
            ->whereKey($data->toPartyId)
            ->where('status', PartyStatus::Active->value)
            ->first();

        if (! $toParty instanceof Party) {
            throw ValidationException::withMessages(['relationship' => 'Choose a person from this profile.']);
        }

        try {
            return DB::transaction(function () use ($user, $fromParty, $data): PartyRelationship {
                $parties = $this->partyWriteLock->parties($fromParty, [(string) $fromParty->getKey(), $data->toPartyId]);
                $fromParty = $parties->firstWhere('id', $fromParty->getKey());
                $toParty = $parties->firstWhere('id', $data->toPartyId);
                if (! $fromParty instanceof Party || ! $toParty instanceof Party
                    || $fromParty->profile_id !== $toParty->profile_id
                    || $fromParty->private_owner_id !== $toParty->private_owner_id
                    || $toParty->status !== PartyStatus::Active) {
                    throw ValidationException::withMessages(['relationship' => 'Choose a person from this profile.']);
                }
                Gate::forUser($user)->authorize('manageRelationships', $fromParty);
                $relationship = PartyRelationship::query()->create([
                    'profile_id' => $fromParty->profile_id,
                    'from_party_id' => $fromParty->getKey(),
                    'to_party_id' => $data->toPartyId,
                    'kind' => $data->kind,
                    'created_by' => $user->getKey(),
                ]);
                $fromParty->loadMissing('profile');
                $this->activityLogger->record($fromParty->profile, $user, $relationship, 'party_relationship_added');

                return $relationship->refresh();
            });
        } catch (QueryException $exception) {
            $isUniqueViolation = $exception->getCode() === '23505'
                || ($exception->errorInfo[0] ?? null) === '23505';
            if (! $isUniqueViolation || ! str_contains($exception->getMessage(), 'party_relationships_from_party_id_to_party_id_kind_unique')) {
                throw $exception;
            }

            throw ValidationException::withMessages(['relationship' => 'This relationship already exists.']);
        }
    }
}
