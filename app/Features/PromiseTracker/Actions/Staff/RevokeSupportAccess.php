<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Staff;

use App\Features\PromiseTracker\Domain\Enums\SupportAccessGrantStatus;
use App\Features\PromiseTracker\Models\SupportAccessGrant;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class RevokeSupportAccess
{
    public function __construct(private SupportAuditLogger $auditLogger) {}

    public function handle(User $actor, SupportAccessGrant $grant): SupportAccessGrant
    {
        return DB::transaction(function () use ($actor, $grant): SupportAccessGrant {
            $actor = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            $lockedGrant = SupportAccessGrant::query()->whereKey($grant->getKey())->lockForUpdate()->firstOrFail();
            $case = SupportCase::query()->whereKey($lockedGrant->case_id)->lockForUpdate()->firstOrFail();
            $lockedGrant->setRelation('supportCase', $case);
            Gate::forUser($actor)->authorize('revoke', $lockedGrant);

            $lockedGrant->forceFill([
                'status' => SupportAccessGrantStatus::Revoked,
                'revoked_at' => now(),
                'revoked_by' => $actor->getKey(),
            ])->save();
            $this->auditLogger->record($actor, 'support_access.revoked', $case, $case->profile, $lockedGrant, ['status' => 'revoked']);

            return $lockedGrant->refresh();
        }, attempts: 3);
    }
}
