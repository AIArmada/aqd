<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileOwnershipOffer;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;

final readonly class CancelWorkspaceOwnership
{
    public function __construct(private ActivityLogger $activity) {}

    public function handle(User $user, string $offerId): void
    {
        DB::transaction(function () use ($user, $offerId): void {
            $profileId = ProfileOwnershipOffer::query()->whereKey($offerId)->value('profile_id');
            abort_unless(is_string($profileId), 404);
            $profile = FinancialProfile::query()->whereKey($profileId)->lockForUpdate()->firstOrFail();
            $offer = ProfileOwnershipOffer::query()->whereKey($offerId)->where('profile_id', $profileId)->lockForUpdate()->firstOrFail();
            $offer->loadMissing('recipient');
            abort_unless($profile->owner_user_id === $user->getKey() || $offer->recipient->user_id === $user->getKey(), 403);
            $offer->delete();
            $this->activity->record($profile, $user, $profile, 'workspace_ownership_cancelled');
        }, attempts: 3);
    }
}
