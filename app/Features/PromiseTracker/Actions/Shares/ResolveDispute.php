<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Actions\Obligations\ChangeObligationStatus;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;

final readonly class ResolveDispute
{
    public function __construct(
        private readonly ChangeObligationStatus $changeStatus,
        private readonly ActivityLogger $activityLogger,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, Obligation $obligation, ?string $note = null): Obligation
    {
        $resolved = $this->changeStatus->handle($user, $obligation, 'resolve_dispute');

        DB::transaction(function () use ($user, $resolved, $note): void {
            $record = $this->writeLock->record((string) $resolved->record_id);
            $record->loadMissing('profile');
            $shares = RecordShare::query()
                ->where('disputed_obligation_id', $resolved->getKey())
                ->whereNotNull('disputed_at')
                ->whereNull('disputed_resolved_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($shares as $share) {
                $share->forceFill([
                    'disputed_resolved_at' => now(),
                    'disputed_resolved_by' => $user->getKey(),
                    'dispute_resolution_note' => $note,
                ])->save();
                $this->activityLogger->record(
                    $record->profile,
                    $user,
                    $share,
                    'record_share_dispute_resolved',
                    after: [
                        'record_id' => $record->getKey(),
                        'share_id' => $share->getKey(),
                        'disputed_obligation_id' => $resolved->getKey(),
                        'obligation_status' => $resolved->status->value,
                        'resolution_note' => $note,
                    ],
                );
            }
        });

        return $resolved->refresh();
    }
}
