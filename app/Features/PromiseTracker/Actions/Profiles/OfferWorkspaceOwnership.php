<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\ProfileOwnershipOffer;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class OfferWorkspaceOwnership
{
    public function __construct(private ActivityLogger $activity) {}

    public function handle(User $user, FinancialProfile $profile, string $recipientId): ProfileOwnershipOffer
    {
        return DB::transaction(function () use ($user, $profile, $recipientId): ProfileOwnershipOffer {
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($user->hasVerifiedEmail() && $profile->owner_user_id === $user->getKey() && ! $profile->is_archived, 403);
            $recipient = $profile->members()->whereKey($recipientId)->lockForUpdate()->firstOrFail();
            $recipient->loadMissing('user');
            if ($recipient->user_id === $user->getKey() || $recipient->role === MemberRole::Owner || $recipient->accepted_at === null || $recipient->revoked_at !== null || ! $recipient->user?->hasVerifiedEmail()) {
                throw ValidationException::withMessages(['ownership' => __('app.ownership_offer_unavailable')]);
            }

            ProfileOwnershipOffer::query()->where('profile_id', $profile->getKey())->delete();
            $offer = ProfileOwnershipOffer::query()->create([
                'profile_id' => $profile->getKey(),
                'offered_by' => $user->getKey(),
                'recipient_member_id' => $recipient->getKey(),
                'expires_at' => now()->addDays(7),
            ]);
            $this->activity->record($profile, $user, $profile, 'workspace_ownership_offered', after: ['recipient_user_id' => $recipient->user_id, 'expires_at' => $offer->expires_at->toIso8601String()]);

            return $offer;
        }, attempts: 3);
    }
}
