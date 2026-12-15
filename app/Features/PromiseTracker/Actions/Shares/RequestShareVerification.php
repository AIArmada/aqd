<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Notifications\ShareVerificationCode;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

final readonly class RequestShareVerification
{
    public const int CODE_MINUTES = 10;

    public const int MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(RecordShare $share): void
    {
        DB::transaction(function () use ($share): void {
            $record = $this->writeLock->record((string) $share->record_id);
            $record->loadMissing('profile');
            $lockedShare = RecordShare::query()->active()->where('record_id', $record->getKey())->whereKey($share->getKey())->lockForUpdate()->firstOrFail();
            $lockedShare->loadMissing('recipientParty.contacts');
            $recipientParty = $lockedShare->recipientParty;
            if ($recipientParty === null) {
                throw ValidationException::withMessages(['share' => 'This link is not addressed to a named recipient, so a verification code cannot be sent.']);
            }
            $email = $this->recipientEmail($recipientParty->contacts);
            if ($email === null) {
                throw ValidationException::withMessages(['share' => 'The named recipient has no email address on file, so a verification code cannot be sent. Ask the recording profile to add one.']);
            }

            $code = (string) random_int(100000, 999999);
            $lockedShare->forceFill([
                'verification_code_hash' => $this->hashCode($lockedShare, $code),
                'verification_expires_at' => now()->addMinutes(self::CODE_MINUTES),
                'verification_attempts' => 0,
            ])->save();

            $this->activityLogger->record(
                $record->profile,
                null,
                $lockedShare,
                'record_share_verification_requested',
                after: ['record_id' => $record->getKey(), 'share_id' => $lockedShare->getKey(), 'recipient_party_id' => $lockedShare->recipient_party_id],
            );

            Notification::route('mail', $email)->notify(new ShareVerificationCode($code, $record->title));
        });
    }

    private function hashCode(RecordShare $share, string $code): string
    {
        return hash('sha256', $share->getKey().':'.$code);
    }

    /** @param iterable<PartyContact> $contacts */
    private function recipientEmail(iterable $contacts): ?string
    {
        $emails = [];
        foreach ($contacts as $contact) {
            $value = trim($contact->value);
            if (filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
                $emails[] = $contact;
            }
        }
        usort($emails, static fn (PartyContact $a, PartyContact $b): int => (int) $b->is_primary <=> (int) $a->is_primary);

        return $emails[0]->value ?? null;
    }
}
