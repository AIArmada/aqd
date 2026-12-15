<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Actions\Data\LinkShareAccountData;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\RecordShareAccountLink;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Links a guest invitation to the recipient's own authenticated account.
 *
 * The link proves only that the account controls the email snapshotted on
 * the invitation at creation. It grants no profile membership, no record
 * rights beyond what the share itself allows, and no balance: the same
 * canonical record and share remain the only ledger path.
 */
final readonly class LinkShareAccount
{
    public function __construct(
        private ActivityLogger $activityLogger,
        private RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, RecordShare $share, LinkShareAccountData $data): RecordShareAccountLink
    {
        if (! $user->hasVerifiedEmail()) {
            throw ValidationException::withMessages(['share' => 'Verify your account email before linking this invitation to your account.']);
        }

        return DB::transaction(function () use ($user, $share): RecordShareAccountLink {
            $record = $this->writeLock->record((string) $share->record_id);
            $record->loadMissing('profile');
            $lockedShare = RecordShare::query()->active()->where('record_id', $record->getKey())->whereKey($share->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedShare->recipient_party_id === null || $lockedShare->recipient_email_snapshot === null) {
                throw ValidationException::withMessages(['share' => 'This invitation has no snapshotted recipient email, so it cannot be linked to an account.']);
            }
            if (mb_strtolower(trim((string) $user->email)) !== mb_strtolower(trim($lockedShare->recipient_email_snapshot))) {
                throw ValidationException::withMessages(['share' => 'This invitation was addressed to a different email address. Sign in with the recipient account to link it.']);
            }

            session()->regenerate();

            $link = RecordShareAccountLink::query()
                ->where('record_share_id', $lockedShare->getKey())
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            $wasRevoked = $link !== null && $link->revoked_at !== null;
            $link ??= new RecordShareAccountLink([
                'record_share_id' => $lockedShare->getKey(),
                'record_id' => $record->getKey(),
                'user_id' => $user->getKey(),
                'recipient_party_id' => $lockedShare->recipient_party_id,
            ]);
            $link->forceFill([
                'recipient_party_id' => $lockedShare->recipient_party_id,
                'email_snapshot' => $lockedShare->recipient_email_snapshot,
                'consented_at' => now(),
                'revoked_at' => null,
            ])->save();

            if ($wasRevoked || $link->wasRecentlyCreated) {
                $this->activityLogger->record(
                    $record->profile,
                    $user,
                    $lockedShare,
                    'record_share_account_linked',
                    after: [
                        'record_id' => $record->getKey(),
                        'share_id' => $lockedShare->getKey(),
                        'recipient_party_id' => $lockedShare->recipient_party_id,
                    ],
                );
            }

            return $link->refresh();
        });
    }
}
