<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Continuity;

use App\Features\PromiseTracker\Actions\Data\LegacyAccessRequestData;
use App\Features\PromiseTracker\Domain\Continuity\OtpCodeHasher;
use App\Features\PromiseTracker\Domain\Enums\LegacyAccessStatus;
use App\Features\PromiseTracker\Models\LegacyAccessRequest;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Notifications\ContinuityVerificationCode;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

final readonly class RequestLegacyAccess
{
    public const int CODE_MINUTES = 10;

    public function __construct(private readonly ActivityLogger $activityLogger, private readonly OtpCodeHasher $otpHasher) {}

    public function handle(TrustedContact $contact, LegacyAccessRequestData $data): LegacyAccessRequest
    {
        $code = (string) random_int(100000, 999999);
        $recipientEmail = null;
        $profileName = null;

        $request = DB::transaction(function () use ($contact, $data, $code, &$recipientEmail, &$profileName): LegacyAccessRequest {
            $locked = TrustedContact::query()->whereKey($contact->getKey())->lockForUpdate()->firstOrFail();
            $locked->loadMissing('profile');

            if (! $locked->reviewIsCurrent()) {
                throw ValidationException::withMessages(['trustedContact' => 'This trusted contact is not currently verified. Ask the workspace owner to re-verify and review the nomination first.']);
            }

            $open = LegacyAccessRequest::query()
                ->where('trusted_contact_id', $locked->getKey())
                ->whereIn('status', [LegacyAccessStatus::Requested->value, LegacyAccessStatus::UnderReview->value, LegacyAccessStatus::Approved->value])
                ->exists();
            if ($open) {
                throw ValidationException::withMessages(['proofReference' => 'An access request is already open for this trusted contact.']);
            }

            $request = LegacyAccessRequest::query()->create([
                'financial_profile_id' => $locked->financial_profile_id,
                'trusted_contact_id' => $locked->getKey(),
                'status' => LegacyAccessStatus::Requested,
                'reason' => $data->reason,
                'proof_reference' => $data->proofReference,
            ]);

            $request->forceFill([
                'verification_code_hash' => $this->otpHasher->hash((string) $request->getKey(), $code),
                'verification_expires_at' => now()->addMinutes(self::CODE_MINUTES),
                'verification_attempts' => 0,
            ])->save();

            $this->activityLogger->record(
                $locked->profile,
                null,
                $request,
                'legacy_access_requested',
                after: ['trusted_contact_id' => $locked->getKey(), 'proof_reference' => $data->proofReference],
            );

            $recipientEmail = $locked->email;
            $profileName = $locked->profile->name;

            return $request->refresh();
        });

        Notification::route('mail', $recipientEmail)->notify(new ContinuityVerificationCode($code, (string) $profileName));

        return $request;
    }
}
