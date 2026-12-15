<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Domain\Enums\ShareVerificationLevel;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class VerifyShareVerification
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(RecordShare $share, ShareVerificationData $data): RecordShare
    {
        $mismatch = DB::transaction(function () use ($share, $data): bool {
            $record = $this->writeLock->record((string) $share->record_id);
            $record->loadMissing('profile');
            $lockedShare = RecordShare::query()->active()->where('record_id', $record->getKey())->whereKey($share->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedShare->verification_code_hash === null || $lockedShare->verification_expires_at === null) {
                throw ValidationException::withMessages(['code' => 'Request a verification code first.']);
            }
            if ($lockedShare->verification_expires_at->isPast()) {
                throw ValidationException::withMessages(['code' => 'This verification code has expired. Request a new one.']);
            }
            if ($lockedShare->verification_attempts >= RequestShareVerification::MAX_ATTEMPTS) {
                throw ValidationException::withMessages(['code' => 'Too many incorrect attempts. Request a new code.']);
            }

            $expected = RequestShareVerification::hashCode($lockedShare, $data->code);
            if (! hash_equals($expected, $lockedShare->verification_code_hash)) {
                $lockedShare->forceFill(['verification_attempts' => $lockedShare->verification_attempts + 1])->save();

                return true;
            }

            $lockedShare->forceFill([
                'verification_level' => ShareVerificationLevel::Verified,
                'verified_at' => now(),
                'verification_code_hash' => null,
                'verification_expires_at' => null,
                'verification_attempts' => 0,
                'verification_resends' => 0,
                'verification_window_started_at' => null,
            ])->save();

            $this->activityLogger->record(
                $record->profile,
                null,
                $lockedShare,
                'record_share_verified',
                after: ['record_id' => $record->getKey(), 'share_id' => $lockedShare->getKey(), 'verification_level' => ShareVerificationLevel::Verified->value],
            );

            return false;
        });

        if ($mismatch) {
            throw ValidationException::withMessages(['code' => 'That verification code is incorrect.']);
        }

        $share->refresh();
        session()->regenerate();
        $grantExpiresAt = $share->expires_at->lessThan(now()->addDay()) ? $share->expires_at : now()->addDay();
        session(['record_share_verified.'.$share->getKey() => [
            'generation' => (int) $share->verification_generation,
            'expires_at' => $grantExpiresAt->toIso8601String(),
        ]]);

        return $share;
    }
}
