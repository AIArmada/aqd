<?php

declare(strict_types=1);

namespace App\Features\Aqd\Persistence;

use App\Features\Aqd\Models\User;
use App\Features\Aqd\Services\StaffMfaSession;

final class SaveAppAuthenticationSecret
{
    public function handle(User $user, #[\SensitiveParameter] ?string $secret): void
    {
        $user->forceFill(['app_authentication_secret' => $secret])->save();

        if (request()->hasSession()) {
            StaffMfaSession::mark($user, request()->session());
        }
    }
}
