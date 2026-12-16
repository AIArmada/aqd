<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Continuity;

use App\Features\Aqd\Domain\Enums\LegacyAccessStatus;
use App\Features\Aqd\Domain\Enums\MemberRole;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\LegacyAccessRequest;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ActivityLogger;
use App\Features\Aqd\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class RevokeLegacyAccessRequest
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly ProfileAccess $profileAccess,
    ) {}

    public function handle(User $user, LegacyAccessRequest $request): LegacyAccessRequest
    {
        $request->loadMissing('profile');
        if (! $this->profileAccess->can($user, $request->profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $request): LegacyAccessRequest {
            $profile = FinancialProfile::query()->whereKey($request->financial_profile_id)->lockForUpdate()->firstOrFail();
            if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }
            $locked = LegacyAccessRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->status->isOpen()) {
                throw ValidationException::withMessages(['request' => 'This request is already closed.']);
            }

            $locked->forceFill(['status' => LegacyAccessStatus::Revoked])->save();
            $this->activityLogger->record(
                $profile,
                $user,
                $locked,
                'legacy_access_request_revoked',
                after: ['status' => LegacyAccessStatus::Revoked->value],
            );

            return $locked->refresh();
        });
    }
}
