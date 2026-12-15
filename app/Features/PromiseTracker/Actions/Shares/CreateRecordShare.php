<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordParty;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class CreateRecordShare
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly RecordWriteLock $writeLock) {}

    /** @return array{share: RecordShare, token: string} */
    public function handle(User $user, Record $record, CreateRecordShareData $data): array
    {
        $record->loadMissing('profile');
        Gate::forUser($user)->authorize('createShare', $record);

        return DB::transaction(function () use ($user, $record, $data): array {
            $lockedRecord = $this->writeLock->record((string) $record->getKey());
            $lockedRecord->loadMissing('profile');
            Gate::forUser($user)->authorize('createShare', $lockedRecord);
            if (! $data->expiresAt->isFuture() || $data->expiresAt->greaterThan(now()->addDays(CreateRecordShareData::MAX_LIFETIME_DAYS))) {
                throw ValidationException::withMessages(['expiresAt' => 'Choose a share expiry within the next 30 days.']);
            }

            $recipient = $this->resolveRecipient($lockedRecord, $data->recipientPartyId);
            $token = Str::random(64);
            $share = $lockedRecord->shares()->create([
                'token_hash' => hash('sha256', $token),
                'created_by' => $user->getKey(),
                'expires_at' => $data->expiresAt,
                'recipient_party_id' => $recipient->party_id,
                'recipient_name' => $recipient->party?->display_name,
                'recipient_email_snapshot' => $this->recipientEmailSnapshot($recipient->party_id),
            ]);
            $this->activityLogger->record(
                $lockedRecord->profile,
                $user,
                $share,
                'record_share_created',
                after: ['record_id' => $lockedRecord->getKey(), 'share_id' => $share->getKey(), 'expires_at' => $share->expires_at->toIso8601String(), 'recipient_party_id' => $recipient->party_id],
            );

            return ['share' => $share, 'token' => $token];
        });
    }

    private function recipientEmailSnapshot(string $partyId): ?string
    {
        $contacts = PartyContact::query()->where('party_id', $partyId)->get();
        $emails = $contacts->filter(static fn (PartyContact $contact): bool => filter_var(trim($contact->value), FILTER_VALIDATE_EMAIL) !== false)
            ->sortByDesc(static fn (PartyContact $contact): int => (int) $contact->is_primary)
            ->values();

        return $emails->first()?->value;
    }

    private function resolveRecipient(Record $record, ?string $recipientPartyId): RecordParty
    {
        $links = $record->partyLinks()
            ->where('role', PartyRole::Counterparty->value)
            ->with('party')
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get();

        if ($recipientPartyId !== null) {
            $selected = $links->firstWhere('party_id', $recipientPartyId);
            if ($selected === null) {
                throw ValidationException::withMessages(['recipientPartyId' => 'Choose a counterparty on this promise as the recipient.']);
            }

            return $selected;
        }

        $primary = $links->where('is_primary', true)->values();
        $selected = $primary->first();
        if ($primary->count() !== 1 || $selected === null) {
            throw ValidationException::withMessages(['recipientPartyId' => 'Choose who this invitation is for. This promise does not have exactly one primary counterparty.']);
        }

        return $selected;
    }
}
