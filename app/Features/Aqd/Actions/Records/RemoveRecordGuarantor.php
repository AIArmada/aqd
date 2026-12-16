<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Records;

use App\Features\Aqd\Domain\Enums\PartyRole;
use App\Features\Aqd\Models\RecordParty;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ActivityLogger;
use App\Features\Aqd\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class RemoveRecordGuarantor
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RecordWriteLock $writeLock) {}

    public function handle(User $user, RecordParty $link): void
    {
        DB::transaction(function () use ($user, $link): void {
            $record = $this->writeLock->record((string) $link->record_id);
            $lockedLink = RecordParty::query()->where('record_id', $record->getKey())->whereKey($link->getKey())->lockForUpdate()->firstOrFail();
            $lockedLink->load('record.profile', 'party');
            Gate::forUser($user)->authorize('update', $lockedLink->record);

            if ($lockedLink->role !== PartyRole::Guarantor) {
                throw ValidationException::withMessages(['guarantor' => 'Only guarantors can be removed here.']);
            }

            $this->activityLogger->record(
                $lockedLink->record->profile,
                $user,
                $lockedLink,
                'record_guarantor_removed',
                before: ['party_id' => $lockedLink->party_id, 'party_name' => $lockedLink->party?->display_name],
            );
            $lockedLink->delete();
        });
    }
}
