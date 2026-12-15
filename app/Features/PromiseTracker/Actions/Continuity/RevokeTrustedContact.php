<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Continuity;

use App\Features\PromiseTracker\Domain\Enums\LegacyAccessStatus;
use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\LegacyAccessRequest;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class RevokeTrustedContact
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function handle(User $user, TrustedContact $contact): TrustedContact
    {
        $contact->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $contact->profile);

        return DB::transaction(function () use ($user, $contact): TrustedContact {
            $profile = FinancialProfile::query()->whereKey($contact->financial_profile_id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('update', $profile);
            $locked = TrustedContact::query()->whereKey($contact->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === TrustedContactStatus::Revoked) {
                throw ValidationException::withMessages(['trustedContact' => 'This trusted contact has already been revoked.']);
            }

            $locked->forceFill([
                'status' => TrustedContactStatus::Revoked,
                'verification_code_hash' => null,
                'verification_expires_at' => null,
            ])->save();

            $openRequests = LegacyAccessRequest::query()
                ->where('trusted_contact_id', $locked->getKey())
                ->whereIn('status', [LegacyAccessStatus::Requested->value, LegacyAccessStatus::UnderReview->value, LegacyAccessStatus::Approved->value])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($openRequests as $openRequest) {
                $openRequest->forceFill(['status' => LegacyAccessStatus::Revoked])->save();
                $this->activityLogger->record(
                    $profile,
                    $user,
                    $openRequest,
                    'legacy_access_request_revoked',
                    after: ['reason' => 'trusted_contact_revoked'],
                );
            }

            $this->activityLogger->record(
                $profile,
                $user,
                $locked,
                'trusted_contact_revoked',
                after: ['email' => $locked->email],
            );

            return $locked->refresh();
        });
    }
}
