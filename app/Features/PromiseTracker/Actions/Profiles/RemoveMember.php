<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class RemoveMember
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RevokeMemberCredentials $revokeMemberCredentials) {}

    public function handle(User $user, ProfileMember $member): ProfileMember
    {
        $member->loadMissing('profile');
        if ($member->user_id !== $user->getKey()) {
            Gate::forUser($user)->authorize('manageMembers', $member->profile);
        }

        if ($member->role === MemberRole::Owner) {
            throw ValidationException::withMessages(['member' => 'The profile owner cannot be removed.']);
        }

        return DB::transaction(function () use ($user, $member): ProfileMember {
            $profile = FinancialProfile::query()->whereKey($member->profile_id)->lockForUpdate()->firstOrFail();
            $locked = ProfileMember::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            $locked->loadMissing('profile');
            $selfDeparture = $locked->user_id === $user->getKey();
            if (! $selfDeparture) {
                Gate::forUser($user)->authorize('manageMembers', $profile);
            }
            if ($selfDeparture && ($locked->accepted_at === null || $locked->revoked_at !== null)) {
                throw ValidationException::withMessages(['member' => __('app.workspace_leave_unavailable')]);
            }
            if ($locked->role === MemberRole::Owner || $locked->user_id === $profile->owner_user_id) {
                throw ValidationException::withMessages(['member' => 'The profile owner cannot be removed.']);
            }

            $locked->forceFill(['revoked_at' => now()])->save();
            $this->revokeMemberCredentials->handle($locked);
            $this->activityLogger->record($locked->profile, $user, $locked, $selfDeparture ? 'member_left' : 'member_removed', after: ['revoked_at' => now()->toIso8601String()]);

            return $locked->refresh();
        });
    }
}
