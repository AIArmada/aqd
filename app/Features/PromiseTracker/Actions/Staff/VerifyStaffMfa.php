<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Staff;

use App\Features\PromiseTracker\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Panel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final readonly class VerifyStaffMfa
{
    public function __construct(private AppAuthentication $authentication) {}

    public function handle(User $user, Panel $panel, #[SensitiveParameter] string $code, #[SensitiveParameter] string $recoveryCode): ?User
    {
        return DB::transaction(function () use ($user, $panel, $code, $recoveryCode): ?User {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            abort_unless($locked instanceof User && $locked->canAccessPanel($panel), 403);
            $secret = $locked->getAppAuthenticationSecret();

            if (blank($secret)) {
                return null;
            }

            $valid = $recoveryCode !== ''
                ? $this->authentication->verifyRecoveryCode($recoveryCode, $locked)
                : $this->authentication->verifyCode($code, $secret, shouldPreventCodeReuse: true);

            if (! $valid) {
                throw ValidationException::withMessages([$recoveryCode !== '' ? 'recovery_code' : 'code' => __('staff.mfa_invalid')]);
            }

            return $locked;
        });
    }
}
