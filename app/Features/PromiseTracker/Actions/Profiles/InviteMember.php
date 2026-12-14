<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Actions\Data\InviteMemberData;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileInvite;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class InviteMember
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function handle(User $user, FinancialProfile $profile, InviteMemberData $data): ProfileInvite
    {
        Gate::forUser($user)->authorize('manageMembers', $profile);

        if ($data->role === MemberRole::Owner) {
            throw ValidationException::withMessages(['role' => 'Invitations can only grant editor or viewer access.']);
        }

        return DB::transaction(function () use ($user, $profile, $data): ProfileInvite {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('manageMembers', $profile);
            $token = Str::random(64);
            $invite = ProfileInvite::query()->create([
                'profile_id' => $profile->getKey(),
                'email' => $data->email,
                'role' => $data->role,
                'token_hash' => hash('sha256', $token),
                'invited_by' => $user->getKey(),
                'expires_at' => now()->addDays(7),
            ]);
            $invite->setAttribute('token', $token);
            $this->activityLogger->record($profile, $user, $invite, 'member_invited', after: [
                'email' => $data->email,
                'role' => $data->role->value,
            ]);

            return $invite;
        });
    }
}
