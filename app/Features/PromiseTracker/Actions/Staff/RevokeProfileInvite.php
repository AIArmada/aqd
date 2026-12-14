<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Staff;

use App\Features\PromiseTracker\Domain\Enums\SupportAccessGrantStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileInvite;
use App\Features\PromiseTracker\Models\SupportAccessGrant;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\PendingInvitationRevocation;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class RevokeProfileInvite
{
    public function __construct(private SupportAuditLogger $auditLogger, private PendingInvitationRevocation $revocation) {}

    public function handle(User $actor, ProfileInvite $invite, SupportCase $case): ProfileInvite
    {
        if ($invite->profile_id !== $case->profile_id) {
            abort(404);
        }

        return DB::transaction(function () use ($actor, $invite, $case): ProfileInvite {
            $actor = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            FinancialProfile::query()->whereKey($case->profile_id)->lockForUpdate()->firstOrFail();
            $activeGrant = SupportAccessGrant::query()
                ->where('case_id', $case->getKey())
                ->where('status', SupportAccessGrantStatus::Approved->value)
                ->whereNull('revoked_at')
                ->where('starts_at', '<=', now())
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if ($activeGrant === null) {
                abort(404);
            }

            $lockedCase = SupportCase::query()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();
            $lockedInvite = ProfileInvite::query()->whereKey($invite->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedInvite->profile_id !== $lockedCase->profile_id || $lockedCase->activeGrant() === null) {
                abort(404);
            }

            Gate::forUser($actor)->authorize('revokeInvite', [$lockedInvite->profile, $lockedCase]);

            $this->revocation->handle($lockedInvite);
            $this->auditLogger->record($actor, 'profile_invite.revoked', $lockedCase, $lockedInvite->profile, $lockedInvite, ['invite_id' => (string) $lockedInvite->getKey(), 'result' => 'revoked']);

            return $lockedInvite->refresh();
        }, attempts: 3);
    }
}
