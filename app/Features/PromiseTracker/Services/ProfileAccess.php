<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Services;

use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class ProfileAccess
{
    public function role(User $user, FinancialProfile $profile): ?MemberRole
    {
        if (FinancialProfile::query()->whereKey($profile->getKey())->where('is_archived', false)->where('owner_user_id', $user->getKey())->exists()) {
            return MemberRole::Owner;
        }

        $role = $profile->members()
            ->where('user_id', $user->getKey())
            ->whereHas('profile', fn (Builder $query): Builder => $query->where('is_archived', false))
            ->whereNotNull('accepted_at')
            ->whereNull('revoked_at')
            ->value('role');

        if ($role instanceof MemberRole) {
            return $role === MemberRole::Owner ? null : $role;
        }

        return is_string($role) && $role !== MemberRole::Owner->value ? MemberRole::tryFrom($role) : null;
    }

    /**
     * @param  list<MemberRole>  $roles
     */
    public function can(User $user, FinancialProfile $profile, array $roles): bool
    {
        $role = $this->role($user, $profile);

        return $role !== null && in_array($role, $roles, true);
    }

    /** @return Builder<FinancialProfile> */
    public function accessibleProfiles(User $user): Builder
    {
        return FinancialProfile::query()
            ->where('is_archived', false)
            ->where(function (Builder $query) use ($user): void {
                $query->where('owner_user_id', $user->getKey())
                    ->orWhereHas('members', function (Builder $memberQuery) use ($user): void {
                        $memberQuery
                            ->where('user_id', $user->getKey())
                            ->whereIn('role', [MemberRole::Editor->value, MemberRole::Viewer->value])
                            ->whereNotNull('accepted_at')
                            ->whereNull('revoked_at');
                    });
            })
            ->oldest('created_at');
    }
}
