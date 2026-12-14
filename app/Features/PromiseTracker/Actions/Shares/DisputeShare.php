<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Actions\Data\DisputeShareData;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Notifications\ShareDisputed as ShareDisputedNotification;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use App\Features\PromiseTracker\Services\RecordShareNotificationRecipients;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

final readonly class DisputeShare
{
    public function __construct(
        private readonly AgreementSnapshot $agreementSnapshot,
        private readonly ActivityLogger $activityLogger,
        private readonly RecordShareNotificationRecipients $recipients,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(RecordShare $share, DisputeShareData $data): RecordShare
    {
        return DB::transaction(function () use ($share, $data): RecordShare {
            $record = $this->writeLock->record((string) $share->record_id);
            $lockedShare = RecordShare::query()->active()->where('record_id', $record->getKey())->whereKey($share->getKey())->lockForUpdate()->firstOrFail();
            $record->loadMissing('profile');
            if ($lockedShare->disputed_at !== null) {
                throw ValidationException::withMessages(['share' => 'A dispute has already been submitted using this link.']);
            }

            $obligation = Obligation::query()
                ->where('record_id', $record->getKey())
                ->whereKey($data->obligationId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($obligation->status, [ObligationStatus::Open, ObligationStatus::Paused], true)) {
                throw ValidationException::withMessages(['obligationId' => 'Only an open or paused obligation can be disputed using this link.']);
            }

            $snapshot = $this->agreementSnapshot->forRecord($record);
            $hash = $this->agreementSnapshot->hash($snapshot);
            $disputeHash = $this->agreementSnapshot->disputeHash($record, $snapshot);
            if (! hash_equals($disputeHash, $data->disputeHash)) {
                throw ValidationException::withMessages(['disputeHash' => 'The displayed promise or financial state has changed. Reload this page and review it again.']);
            }

            $beforeStatus = $obligation->status->value;
            $obligation->forceFill(['status' => ObligationStatus::Disputed])->save();

            $lockedShare->forceFill([
                'disputed_at' => now(),
                'disputed_obligation_id' => $obligation->getKey(),
                'disputed_name' => $data->name,
                'dispute_note' => $data->note,
            ])->save();
            $this->activityLogger->record(
                $record->profile,
                null,
                $lockedShare,
                'record_share_disputed',
                before: ['obligation_statuses' => [$obligation->getKey() => $beforeStatus]],
                after: [
                    'record_id' => $record->getKey(),
                    'share_id' => $lockedShare->getKey(),
                    'disputed_name' => $data->name,
                    'dispute_note' => $data->note,
                    'disputed_obligation_id' => $obligation->getKey(),
                    'agreement_hash' => $hash,
                    'dispute_hash' => $disputeHash,
                ],
            );

            $recipients = $this->recipients->forRecord($record, NotificationType::ShareDisputed);
            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, new ShareDisputedNotification([
                    'profile_id' => $record->profile->getKey(),
                    'record_id' => $record->getKey(),
                    'title' => $record->title,
                    'share_id' => $lockedShare->getKey(),
                    'actor_name' => $data->name,
                ]));
            }

            return $lockedShare->refresh();
        });
    }
}
