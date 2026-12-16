<?php

declare(strict_types=1);

namespace App\Features\Aqd\Policies;

use App\Features\Aqd\Models\User;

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
