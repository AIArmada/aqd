<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Models\RecordShareAccountLink;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Owner-side revocation of a guest account link. The recording profile can
 * end a link at any time; the holder can unlink themselves separately.
 */
final readonly class RevokeShareAccountLink
{
    public function __construct(
        private ActivityLogger $activityLogger,
        private RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, RecordShareAccountLink $link): RecordShareAccountLink
    {
        $link->loadMissing('share.record.profile');
        $share = $link->share;
        if ($share === null) {
            throw ValidationException::withMessages(['share' => 'This linked account no longer exists.']);
        }
        Gate::forUser($user)->authorize('createShare', $share->record);

        return DB::transaction(function () use ($user, $link): RecordShareAccountLink {
            $record = $this->writeLock->record((string) $link->record_id);
            $record->loadMissing('profile');
            $lockedLink = RecordShareAccountLink::query()->whereKey($link->getKey())->where('revoked_at', null)->lockForUpdate()->first();
            if (! $lockedLink instanceof RecordShareAccountLink) {
                throw ValidationException::withMessages(['share' => 'This linked account has already been revoked.']);
            }

            $lockedLink->forceFill(['revoked_at' => now()])->save();
            $lockedShare = $lockedLink->share;
            if ($lockedShare === null) {
                throw ValidationException::withMessages(['share' => 'This linked account no longer exists.']);
            }
            $this->activityLogger->record(
                $record->profile,
                $user,
                $lockedShare,
                'record_share_account_revoked_by_owner',
                after: [
                    'record_id' => $record->getKey(),
                    'share_id' => $lockedLink->record_share_id,
                    'recipient_party_id' => $lockedLink->recipient_party_id,
                    'linked_user_id' => $lockedLink->user_id,
                ],
            );

            return $lockedLink->refresh();
        });
    }
}
