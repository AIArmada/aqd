<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Continuity;

use App\Features\PromiseTracker\Domain\Continuity\OtpCodeHasher;
use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ContinuityVerificationCode;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

final readonly class ResendTrustedContactVerification
{
    public const int MAX_RESENDS = 3;

    public const int WINDOW_MINUTES = 60;

    public const int COOLDOWN_SECONDS = 60;

    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly OtpCodeHasher $otpHasher,
    ) {}

    public function handle(User $user, TrustedContact $contact): TrustedContact
    {
        $contact->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $contact->profile);

        $code = (string) random_int(100000, 999999);
        $contact = DB::transaction(function () use ($user, $contact, $code): TrustedContact {
            $profile = FinancialProfile::query()->whereKey($contact->financial_profile_id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('update', $profile);
            $locked = TrustedContact::query()->whereKey($contact->getKey())->lockForUpdate()->firstOrFail();
            $locked->loadMissing('profile');

            if ($locked->status !== TrustedContactStatus::Nominated) {
                throw ValidationException::withMessages(['trustedContact' => 'Only a nominated trusted contact can be sent a new verification code.']);
            }

            $now = now();
            $windowStartedAt = $locked->verification_window_started_at;
            $windowActive = $windowStartedAt !== null && $windowStartedAt->greaterThan($now->copy()->subMinutes(self::WINDOW_MINUTES));
            $resends = $windowActive ? (int) $locked->verification_resends : 0;
            $attempts = $windowActive ? (int) $locked->verification_attempts : 0;

            if ($locked->verification_expires_at !== null) {
                $lastIssuedAt = $locked->verification_expires_at->copy()->subMinutes(NominateTrustedContact::CODE_MINUTES);
                if ($now->lt($lastIssuedAt->addSeconds(self::COOLDOWN_SECONDS))) {
                    throw ValidationException::withMessages(['trustedContact' => 'Wait before requesting another verification code.']);
                }
            }

            if ($resends >= self::MAX_RESENDS) {
                throw ValidationException::withMessages(['trustedContact' => 'Too many verification codes requested for this contact. Wait before trying again.']);
            }

            if ($attempts >= VerifyTrustedContact::MAX_ATTEMPTS) {
                throw ValidationException::withMessages(['trustedContact' => 'Too many incorrect attempts for this contact. Wait before requesting another code.']);
            }

            $locked->forceFill([
                'verification_code_hash' => $this->otpHasher->hash((string) $locked->getKey(), $code),
                'verification_expires_at' => $now->addMinutes(NominateTrustedContact::CODE_MINUTES),
                'verification_attempts' => $attempts,
                'verification_resends' => $resends + 1,
                'verification_window_started_at' => $windowActive ? $windowStartedAt : $now,
            ])->save();

            $this->activityLogger->record(
                $profile,
                $user,
                $locked,
                'trusted_contact_verification_resent',
                after: ['email' => $locked->email],
            );

            return $locked->refresh();
        });

        Notification::route('mail', $contact->email)->notify(new ContinuityVerificationCode($code, $contact->profile->name));

        return $contact;
    }
}
