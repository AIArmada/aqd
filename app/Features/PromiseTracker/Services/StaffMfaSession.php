<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Services;

use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\Session\Session;

final class StaffMfaSession
{
    private const int MAX_MARKER_AGE_SECONDS = 900;

    public static function mark(User $user, Session $session): void
    {
        $secret = $user->getAppAuthenticationSecret();
        if ($secret === null || $secret === '') {
            self::clear($session);

            return;
        }

        $session->put([
            'staff_mfa_verified_user_id' => (string) $user->getAuthIdentifier(),
            'staff_mfa_verified_at' => now()->getTimestamp(),
            'staff_mfa_verified_secret_hash' => hash('sha256', $secret),
        ]);
    }

    public static function isFresh(User $user, Session $session): bool
    {
        $secret = $user->getAppAuthenticationSecret();
        $verifiedAt = $session->get('staff_mfa_verified_at');
        $secretHash = $session->get('staff_mfa_verified_secret_hash');
        $markerAge = is_int($verifiedAt) ? now()->getTimestamp() - $verifiedAt : null;

        return $secret !== null
            && $secret !== ''
            && $session->get('staff_mfa_verified_user_id') === (string) $user->getAuthIdentifier()
            && is_string($secretHash)
            && hash_equals(hash('sha256', $secret), $secretHash)
            && $markerAge !== null
            && $markerAge >= 0
            && $markerAge <= self::MAX_MARKER_AGE_SECONDS;
    }

    public static function clear(Session $session): void
    {
        $session->forget(['staff_mfa_verified_user_id', 'staff_mfa_verified_at', 'staff_mfa_verified_secret_hash']);
    }
}
