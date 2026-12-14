<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PendingInvitationRevocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class CancelInvitation
{
    public function __construct(private ActivityLogger $activity, private PendingInvitationRevocation $revocation) {}

    public function handle(User $actor, FinancialProfile $profile, string $inviteId): void
    {
        DB::transaction(function () use ($actor, $profile, $inviteId): void {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('manageMembers', $profile);
            $invite = $profile->invites()->whereKey($inviteId)->lockForUpdate()->firstOrFail();
            $this->revocation->handle($invite);
            $this->activity->record($profile, $actor, $invite, 'member_invitation_revoked');
        }, attempts: 3);
    }
}
