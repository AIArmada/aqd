<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Continuity;

use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Domain\Continuity\OtpCodeHasher;
use App\Features\PromiseTracker\Domain\Enums\LegacyAccessStatus;
use App\Features\PromiseTracker\Models\LegacyAccessRequest;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class VerifyLegacyAccessRequest
{
    public const int MAX_ATTEMPTS = 5;

    public function __construct(private readonly ActivityLogger $activityLogger, private readonly OtpCodeHasher $otpHasher) {}

    public function handle(LegacyAccessRequest $request, ShareVerificationData $data): LegacyAccessRequest
    {
        $mismatch = DB::transaction(function () use ($request, $data): bool {
            $locked = LegacyAccessRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
            $locked->loadMissing('profile', 'trustedContact');

            if ($locked->status !== LegacyAccessStatus::Requested) {
                throw ValidationException::withMessages(['code' => 'This request is not awaiting verification.']);
            }
            if (! $locked->trustedContact->reviewIsCurrent()) {
                throw ValidationException::withMessages(['code' => 'This trusted contact is no longer verified and current.']);
            }
            if ($locked->verification_code_hash === null || $locked->verification_expires_at === null) {
                throw ValidationException::withMessages(['code' => 'Request a new code first.']);
            }
            if ($locked->verification_expires_at->isPast()) {
                throw ValidationException::withMessages(['code' => 'This verification code has expired. Submit a new request.']);
            }
            if ($locked->verification_attempts >= self::MAX_ATTEMPTS) {
                throw ValidationException::withMessages(['code' => 'Too many incorrect attempts. Submit a new request.']);
            }
            if (! $this->otpHasher->matches((string) $locked->getKey(), $data->code, $locked->verification_code_hash)) {
                $locked->forceFill(['verification_attempts' => $locked->verification_attempts + 1])->save();

                return true;
            }

            $locked->forceFill([
                'status' => LegacyAccessStatus::UnderReview,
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
                'legacy_access_request_verified',
                after: ['status' => LegacyAccessStatus::UnderReview->value],
            );

            return false;
        });

        if ($mismatch) {
            throw ValidationException::withMessages(['code' => 'That verification code is incorrect.']);
        }

        return $request->refresh();
    }
}
