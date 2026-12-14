<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Auth;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\DeleteNotificationPreference;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\NotificationPreference;
use App\Features\PromiseTracker\Actions\Evidence\ScheduleEvidenceDisposal;
use App\Features\PromiseTracker\Domain\Queries\AccountDeletionReadiness;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileInvite;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class DeleteUserAccount
{
    public function __construct(
        private DeleteNotificationPreference $deletePreference,
        private AccountDeletionReadiness $readiness,
        private ScheduleEvidenceDisposal $scheduleEvidenceDisposal,
    ) {}

    public function handle(User $user, bool $disposeOwnedEvidence = false, bool $retainHistoricalAttribution = false): void
    {
        DB::transaction(function () use ($user, $disposeOwnedEvidence, $retainHistoricalAttribution): void {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            $blockers = $this->readiness->blockers($locked, lockAffectedProfiles: true, disposeOwnedEvidence: $disposeOwnedEvidence, retainHistoricalAttribution: $retainHistoricalAttribution);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['account' => array_map(static fn (string $key): string => (string) __($key), $blockers)]);
            }

            $ownedProfiles = FinancialProfile::query()->where('owner_user_id', $locked->getKey())->select('id');

            if ($disposeOwnedEvidence) {
                foreach (Attachment::query()->whereIn('profile_id', $ownedProfiles)->where('recorded_by', $locked->getKey())->whereNotNull('disk_path')->lazyById(100) as $attachment) {
                    if ($attachment->disk_path !== null) {
                        $this->scheduleEvidenceDisposal->handle($attachment->disk_path);
                    }
                }
            }

            FinancialProfile::query()->where('owner_user_id', $locked->getKey())->delete();

            RecordShare::query()->where('created_by', $locked->getKey())
                ->whereNull('revoked_at')->update(['revoked_at' => now()]);

            ProfileInvite::query()->where(fn (Builder $invites): Builder => $invites
                ->where('email', StringNormalizer::lowercase($locked->email))
                ->orWhere('invited_by', $locked->getKey()))
                ->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

            $locked->notifications()->delete();
            Password::broker()->deleteToken($locked);

            foreach (NotificationPreference::query()->whereMorphedTo('user', $locked)->get() as $preference) {
                if (! $this->deletePreference->execute($locked, $preference->id)) {
                    throw new RuntimeException('Unable to delete notification preference.');
                }
            }

            if (! $locked->delete()) {
                throw new RuntimeException('Unable to delete account.');
            }
        }, attempts: 3);
    }
}
