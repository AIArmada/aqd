<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Parties;

use App\Features\PromiseTracker\Actions\Data\ResolveCounterpartyData;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ResolveCounterparty
{
    public function handle(FinancialProfile $profile, ResolveCounterpartyData $data, ?string $privateOwnerId): Party
    {
        $normalisedName = Str::lower($data->name);

        if ($data->partyId !== null) {
            $party = $profile->parties()->inNamespace($privateOwnerId)
                ->whereKey($data->partyId)
                ->where('status', PartyStatus::Active->value)
                ->first();

            if (! $party instanceof Party) {
                throw ValidationException::withMessages(['name' => 'Choose a person from this profile.']);
            }

            return $party;
        }

        $existing = $profile->parties()->inNamespace($privateOwnerId)
            ->where('status', PartyStatus::Active->value)
            ->whereRaw('LOWER(display_name) = ?', [$normalisedName])
            ->first();

        if ($existing instanceof Party) {
            return $existing;
        }

        try {
            return $profile->parties()->create([
                'private_owner_id' => $privateOwnerId,
                'kind' => $data->kind,
                'display_name' => $data->name,
                'status' => PartyStatus::Active,
            ]);
        } catch (QueryException $exception) {
            $isUniqueViolation = $exception->getCode() === '23505'
                || ($exception->errorInfo[0] ?? null) === '23505';
            if (! $isUniqueViolation || ! (str_contains($exception->getMessage(), 'parties_profile_display_name_active_unique') || str_contains($exception->getMessage(), 'parties_private_display_name_active_unique'))) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'name' => 'This person was added by another request. Choose them from the list.',
            ]);
        }
    }
}
