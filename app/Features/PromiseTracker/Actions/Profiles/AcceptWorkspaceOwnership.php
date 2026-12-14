<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileOwnershipOffer;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class AcceptWorkspaceOwnership
{
    public function __construct(
        private ActivityLogger $activity,
        private RevokeMemberCredentials $revoke,
        private CreatePersonalProfile $createPersonalProfile,
    ) {}

    public function handle(User $user, string $offerId): FinancialProfile
    {
        return DB::transaction(function () use ($user, $offerId): FinancialProfile {
            $candidate = ProfileOwnershipOffer::query()->with('recipient')->whereKey($offerId)->firstOrFail();
            abort_unless($candidate->recipient->user_id === $user->getKey(), 403);
            $accounts = User::query()->whereKey([$candidate->offered_by, $user->getKey()])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $previous = $accounts->get($candidate->offered_by);
            $recipient = $accounts->get($user->getKey());
            abort_unless($previous instanceof User && $recipient instanceof User && $recipient->hasVerifiedEmail(), 403);

            $profile = FinancialProfile::query()->whereKey($candidate->profile_id)->lockForUpdate()->firstOrFail();
            $offer = ProfileOwnershipOffer::query()->whereKey($offerId)->where('profile_id', $profile->getKey())->lockForUpdate()->firstOrFail();
            $members = $profile->members()->whereIn('user_id', [$previous->getKey(), $recipient->getKey()])->orderBy('id')->lockForUpdate()->get()->keyBy('user_id');
            $oldMember = $members->get($previous->getKey());
            $newMember = $members->get($recipient->getKey());
            if ($profile->is_archived || $profile->owner_user_id !== $previous->getKey() || $offer->offered_by !== $previous->getKey() || $offer->expires_at->lte(now())
                || $oldMember === null || $oldMember->role !== MemberRole::Owner || $oldMember->accepted_at === null || $oldMember->revoked_at !== null
                || $newMember === null || $newMember->getKey() !== $offer->recipient_member_id || $newMember->role === MemberRole::Owner || $newMember->accepted_at === null || $newMember->revoked_at !== null) {
                throw ValidationException::withMessages(['ownership' => __('app.ownership_offer_unavailable')]);
            }

            $offer->delete();
            $oldMember->forceFill(['role' => MemberRole::Viewer, 'revoked_at' => now()])->save();
            $newMember->forceFill(['role' => MemberRole::Owner])->save();
            $profile->forceFill(['owner_user_id' => $recipient->getKey()])->save();
            $this->revoke->handle($oldMember);
            $this->revoke->handle($newMember);
            $profile->invites()->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->activity->record($profile, $recipient, $profile, 'workspace_ownership_transferred', before: ['owner_user_id' => $previous->getKey()], after: ['owner_user_id' => $recipient->getKey()]);

            if (! $previous->financialProfiles()->where('is_archived', false)->exists()) {
                $this->createPersonalProfile->handle($previous);
            }

            return $profile;
        }, attempts: 3);
    }
}
