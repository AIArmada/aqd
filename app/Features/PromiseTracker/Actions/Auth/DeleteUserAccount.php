<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Auth;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\DeleteNotificationPreference;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\NotificationPreference;
use App\Features\PromiseTracker\Domain\Queries\AccountDeletionReadiness;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class DeleteUserAccount
{
    public function __construct(
        private DeleteNotificationPreference $deletePreference,
        private AccountDeletionReadiness $readiness,
    ) {}

    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            $blockers = $this->readiness->blockers($locked, lockOwnedProfiles: true);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['account' => array_map(static fn (string $key): string => (string) __($key), $blockers)]);
            }

            foreach (NotificationPreference::query()->whereMorphedTo('user', $locked)->get() as $preference) {
                if (! $this->deletePreference->execute($locked, $preference->id)) {
                    throw new RuntimeException('Unable to delete notification preference.');
                }
            }

            if (! $locked->delete()) {
                throw new RuntimeException('Unable to delete account.');
            }
        });
    }
}
