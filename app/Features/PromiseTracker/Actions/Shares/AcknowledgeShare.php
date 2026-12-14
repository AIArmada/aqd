<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Actions\Data\AcknowledgeShareData;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Notifications\ShareAcknowledged as ShareAcknowledgedNotification;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use App\Features\PromiseTracker\Services\RecordShareNotificationRecipients;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

final readonly class AcknowledgeShare
{
    public function __construct(
        private readonly AgreementSnapshot $agreementSnapshot,
        private readonly ActivityLogger $activityLogger,
        private readonly RecordShareNotificationRecipients $recipients,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(RecordShare $share, AcknowledgeShareData $data): RecordShare
    {
        return DB::transaction(function () use ($share, $data): RecordShare {
            $record = $this->writeLock->record((string) $share->record_id);
            $lockedShare = RecordShare::query()->active()->where('record_id', $record->getKey())->whereKey($share->getKey())->lockForUpdate()->firstOrFail();
            $record->loadMissing('profile');
            $obligations = Obligation::query()
                ->where('record_id', $record->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            ObligationChargeTerm::query()
                ->whereIn('obligation_id', $obligations->modelKeys())
                ->orderBy('obligation_id')
                ->lockForUpdate()
                ->get();

            $snapshot = $this->agreementSnapshot->forRecord($record);
            $hash = $this->agreementSnapshot->hash($snapshot);
            if (! hash_equals($hash, $data->agreementHash)) {
                throw ValidationException::withMessages(['agreementHash' => 'The displayed agreement has changed. Reload this page and review it again.']);
            }

            $lockedShare->assertRecipientName($data->name);

            if ($lockedShare->acknowledged_at !== null && $lockedShare->acknowledged_hash !== null && hash_equals($hash, $lockedShare->acknowledged_hash)) {
                throw ValidationException::withMessages(['share' => 'This link has already acknowledged the current version.']);
            }

            if ($lockedShare->disputed_at !== null && $lockedShare->disputed_resolved_at === null) {
                throw ValidationException::withMessages(['share' => 'This promise is disputed and cannot be acknowledged.']);
            }

            $before = $lockedShare->acknowledged_at === null ? null : [
                'acknowledged_name' => $lockedShare->acknowledged_name,
                'acknowledged_hash' => $lockedShare->acknowledged_hash,
                'acknowledged_snapshot' => $lockedShare->acknowledged_snapshot,
                'acknowledged_at' => $lockedShare->acknowledged_at->toIso8601String(),
            ];

            $lockedShare->forceFill([
                'acknowledged_at' => now(),
                'acknowledged_name' => $data->name,
                'acknowledged_hash' => $data->agreementHash,
                'acknowledged_snapshot' => $snapshot,
            ])->save();
            $this->activityLogger->record(
                $record->profile,
                null,
                $lockedShare,
                'record_share_acknowledged',
                before: $before,
                after: [
                    'record_id' => $record->getKey(),
                    'share_id' => $lockedShare->getKey(),
                    'acknowledged_name' => $data->name,
                    'acknowledged_hash' => $data->agreementHash,
                    'verification_level' => $lockedShare->verification_level->value,
                ],
            );

            $recipients = $this->recipients->forRecord($record, NotificationType::ShareAcknowledged);
            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, new ShareAcknowledgedNotification([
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
