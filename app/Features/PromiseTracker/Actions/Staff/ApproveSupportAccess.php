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
use Illuminate\Validation\ValidationException;

final readonly class ApproveSupportAccess
{
    public function __construct(private SupportAuditLogger $auditLogger) {}

    public function handle(User $approver, SupportAccessGrant $grant, int $durationMinutes = 60): SupportAccessGrant
    {
        if (! in_array($durationMinutes, range(1, 60), true)) {
            throw ValidationException::withMessages(['durationMinutes' => 'Support access can last at most 60 minutes.']);
        }

        return DB::transaction(function () use ($approver, $grant, $durationMinutes): SupportAccessGrant {
            $approver = User::query()->whereKey($approver->getKey())->lockForUpdate()->firstOrFail();
            $lockedGrant = SupportAccessGrant::query()->whereKey($grant->getKey())->lockForUpdate()->firstOrFail();
            $case = SupportCase::query()->whereKey($lockedGrant->case_id)->lockForUpdate()->firstOrFail();
            $lockedGrant->setRelation('supportCase', $case);

            if ($lockedGrant->requested_by === $approver->getKey()) {
                throw ValidationException::withMessages(['grant' => 'The requester cannot approve their own support access request.']);
            }

            Gate::forUser($approver)->authorize('approve', $lockedGrant);

            $lockedGrant->forceFill([
                'approved_by' => $approver->getKey(),
                'status' => SupportAccessGrantStatus::Approved,
                'starts_at' => now(),
                'expires_at' => now()->addMinutes($durationMinutes),
            ])->save();
            $this->auditLogger->record($approver, 'support_access.approved', $case, $case->profile, $lockedGrant, ['status' => 'approved']);

            return $lockedGrant->refresh();
        }, attempts: 3);
    }
}
