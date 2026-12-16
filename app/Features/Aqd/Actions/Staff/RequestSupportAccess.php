<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Staff;

use App\Features\Aqd\Domain\Enums\SupportAccessGrantStatus;
use App\Features\Aqd\Models\SupportAccessGrant;
use App\Features\Aqd\Models\SupportCase;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\SupportAuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class RequestSupportAccess
{
    public function __construct(private SupportAuditLogger $auditLogger) {}

    public function handle(User $requester, SupportCase $case): SupportAccessGrant
    {
        return DB::transaction(function () use ($requester, $case): SupportAccessGrant {
            $requester = User::query()->whereKey($requester->getKey())->lockForUpdate()->firstOrFail();
            $lockedCase = SupportCase::query()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($requester)->authorize('request', [SupportAccessGrant::class, $lockedCase]);

            $existingRequest = $lockedCase->grants()
                ->whereIn('status', [SupportAccessGrantStatus::Pending->value, SupportAccessGrantStatus::Approved->value])
                ->where(function (Builder $query): void {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->whereNull('revoked_at')
                ->exists();

            if ($existingRequest) {
                throw ValidationException::withMessages(['case' => 'An active or pending support access request already exists.']);
            }

            $grant = $lockedCase->grants()->create([
                'requested_by' => $requester->getKey(),
                'status' => SupportAccessGrantStatus::Pending,
            ]);

            $this->auditLogger->record($requester, 'support_access.requested', $lockedCase, $lockedCase->profile, $grant, ['status' => 'pending']);

            return $grant;
        }, attempts: 3);
    }
}
