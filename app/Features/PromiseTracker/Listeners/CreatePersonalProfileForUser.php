<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Listeners;

use App\Features\PromiseTracker\Actions\Profiles\CreatePersonalProfile;
use App\Features\PromiseTracker\Models\User;

final readonly class CreatePersonalProfileForUser
{
    public function __construct(private CreatePersonalProfile $createPersonalProfile) {}

    public function handle(User $user): void
    {
        $this->createPersonalProfile->handle($user);
    }
}
