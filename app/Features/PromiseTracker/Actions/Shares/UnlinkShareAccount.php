<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\RecordShareAccountLink;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class UnlinkShareAccount
{
    public function __construct(
        private ActivityLogger $activityLogger,
        private RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, RecordShare $share): RecordShareAccountLink
    {
        return DB::transaction(function () use ($user, $share): RecordShareAccountLink {
            $record = $this->writeLock->record((string) $share->record_id);
            $record->loadMissing('profile');
            $lockedShare = RecordShare::query()->where('record_id', $record->getKey())->whereKey($share->getKey())->lockForUpdate()->firstOrFail();

            $link = RecordShareAccountLink::query()
                ->where('record_share_id', $lockedShare->getKey())
                ->where('user_id', $user->getKey())
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->first();
            if (! $link instanceof RecordShareAccountLink) {
                throw ValidationException::withMessages(['share' => 'This invitation is not linked to your account.']);
            }

            $link->forceFill(['revoked_at' => now()])->save();
            $this->activityLogger->record(
                $record->profile,
                $user,
                $lockedShare,
                'record_share_account_unlinked',
                after: [
                    'record_id' => $record->getKey(),
                    'share_id' => $lockedShare->getKey(),
                    'recipient_party_id' => $lockedShare->recipient_party_id,
                ],
            );

            return $link->refresh();
        });
    }
}
