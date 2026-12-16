<?php

declare(strict_types=1);

namespace App\Features\Aqd\Listeners;

use App\Features\Aqd\Actions\Profiles\CreatePersonalProfile;
use App\Features\Aqd\Models\User;

final readonly class CreatePersonalProfileForUser
{
    public function __construct(private CreatePersonalProfile $createPersonalProfile) {}

    public function handle(User $user): void
    {
        $this->createPersonalProfile->handle($user);
    }
}
