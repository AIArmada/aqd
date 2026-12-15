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

            $locked->forceFill([
                'verification_code_hash' => $this->otpHasher->hash((string) $locked->getKey(), $code),
                'verification_expires_at' => now()->addMinutes(NominateTrustedContact::CODE_MINUTES),
                'verification_attempts' => 0,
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
