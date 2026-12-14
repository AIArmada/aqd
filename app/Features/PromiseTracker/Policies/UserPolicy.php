<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Policies;

use App\Features\PromiseTracker\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('staffAccess.viewAny');
    }

    public function view(User $user, User $target): bool
    {
        return $user->can('staffAccess.viewAny');
    }
}
