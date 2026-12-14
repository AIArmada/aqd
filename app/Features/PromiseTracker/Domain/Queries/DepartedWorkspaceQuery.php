<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class DepartedWorkspaceQuery
{
    /** @return Builder<ProfileMember> */
    public function forUser(User $user): Builder
    {
        return ProfileMember::query()->where('user_id', $user->getKey())
            ->whereNotNull('accepted_at')
            ->whereNotNull('revoked_at')
            ->whereHas('profile', fn (Builder $profiles): Builder => $profiles->where('owner_user_id', '!=', $user->getKey()));
    }
}
