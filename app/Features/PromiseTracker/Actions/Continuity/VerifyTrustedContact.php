<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Continuity;

use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Domain\Continuity\OtpCodeHasher;
use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class VerifyTrustedContact
{
    public const int MAX_ATTEMPTS = 5;

    public const int REVIEW_DAYS = 180;

    public function __construct(private readonly ActivityLogger $activityLogger, private readonly OtpCodeHasher $otpHasher) {}

    public function handle(TrustedContact $contact, ShareVerificationData $data): TrustedContact
    {
        $mismatch = DB::transaction(function () use ($contact, $data): bool {
            $locked = TrustedContact::query()->whereKey($contact->getKey())->lockForUpdate()->firstOrFail();
            $locked->loadMissing('profile');

            if ($locked->status !== TrustedContactStatus::Nominated) {
                throw ValidationException::withMessages(['code' => 'This trusted contact is not awaiting verification.']);
            }
            if ($locked->verification_code_hash === null || $locked->verification_expires_at === null) {
                throw ValidationException::withMessages(['code' => 'Request a new verification code from the workspace owner.']);
            }
            if ($locked->verification_expires_at->isPast()) {
                throw ValidationException::withMessages(['code' => 'This verification code has expired. Ask the workspace owner to resend it.']);
            }
            if ($locked->verification_attempts >= self::MAX_ATTEMPTS) {
                throw ValidationException::withMessages(['code' => 'Too many incorrect attempts. Ask the workspace owner to nominate you again.']);
            }
            if (! $this->otpHasher->matches((string) $locked->getKey(), $data->code, $locked->verification_code_hash)) {
                $locked->forceFill(['verification_attempts' => $locked->verification_attempts + 1])->save();

                return true;
            }

            $locked->forceFill([
                'status' => TrustedContactStatus::Verified,
                'verified_at' => now(),
                'last_reviewed_at' => now(),
                'review_due_at' => now()->addDays(self::REVIEW_DAYS),
                'verification_code_hash' => null,
                'verification_expires_at' => null,
                'verification_attempts' => 0,
                'verification_resends' => 0,
                'verification_window_started_at' => null,
            ])->save();

            $this->activityLogger->record(
                $locked->profile,
                null,
                $locked,
                'trusted_contact_verified',
                after: ['email' => $locked->email, 'review_due_at' => $locked->review_due_at?->toIso8601String()],
            );

            return false;
        });

        if ($mismatch) {
            throw ValidationException::withMessages(['code' => 'That verification code is incorrect.']);
        }

        return $contact->refresh();
    }
}
