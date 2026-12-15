<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Continuity;

use App\Features\PromiseTracker\Actions\Data\NominateTrustedContactData;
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

final readonly class NominateTrustedContact
{
    public const int CODE_MINUTES = 10;

    public function __construct(private readonly ActivityLogger $activityLogger, private readonly OtpCodeHasher $otpHasher) {}

    public function handle(User $user, FinancialProfile $profile, NominateTrustedContactData $data): TrustedContact
    {
        Gate::forUser($user)->authorize('update', $profile);

        $code = (string) random_int(100000, 999999);

        $contact = DB::transaction(function () use ($user, $profile, $data, $code): TrustedContact {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('update', $profile);

            $duplicate = TrustedContact::query()
                ->where('financial_profile_id', $profile->getKey())
                ->whereRaw('lower(email) = ?', [$data->email])
                ->where('status', '!=', TrustedContactStatus::Revoked->value)
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['email' => 'This person is already a trusted contact for this workspace.']);
            }

            $contact = TrustedContact::query()->create([
                'financial_profile_id' => $profile->getKey(),
                'nominated_by' => $user->getKey(),
                'name' => $data->name,
                'email' => $data->email,
                'status' => TrustedContactStatus::Nominated,
            ]);

            $contact->forceFill([
                'verification_code_hash' => $this->otpHasher->hash((string) $contact->getKey(), $code),
                'verification_expires_at' => now()->addMinutes(self::CODE_MINUTES),
                'verification_window_started_at' => now(),
                'verification_attempts' => 0,
                'verification_resends' => 1,
                'verification_window_started_at' => now(),
            ])->save();

            $this->activityLogger->record(
                $profile,
                $user,
                $contact,
                'trusted_contact_nominated',
                after: ['name' => $data->name, 'email' => $data->email],
            );

            return $contact->refresh();
        });

        Notification::route('mail', $data->email)->notify(new ContinuityVerificationCode($code, $profile->name));

        return $contact;
    }
}
