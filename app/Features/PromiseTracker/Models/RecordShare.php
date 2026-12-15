<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\DisputeAspect;
use App\Features\PromiseTracker\Domain\Enums\ShareVerificationLevel;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Database\Factories\RecordShareFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 * @property string|null $acknowledged_hash
 * @property array<string, mixed>|null $acknowledged_snapshot
 * @property Carbon|null $acknowledged_at
 * @property Carbon|null $disputed_at
 * @property ShareVerificationLevel $verification_level
 * @property DisputeAspect|null $disputed_aspect
 * @property Carbon|null $verified_at
 * @property string|null $recipient_email_snapshot
 * @property Carbon|null $verification_window_started_at
 * @property Carbon|null $verification_expires_at
 * @property Carbon|null $last_accessed_at
 * @property Carbon|null $disputed_resolved_at
 * @property Carbon|null $disputed_claimed_on
 * @property-read Record $record
 * @property-read Party|null $recipientParty
 */
final class RecordShare extends Model
{
    #[\Override]
    protected $table = 'record_shares';

    /** @use HasFactory<RecordShareFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = [
        'record_id', 'token_hash', 'created_by', 'expires_at', 'revoked_at', 'acknowledged_at',
        'acknowledged_name', 'acknowledged_hash', 'acknowledged_snapshot', 'disputed_at', 'disputed_obligation_id', 'disputed_name', 'dispute_note',
        'recipient_party_id', 'recipient_name', 'last_accessed_at', 'access_count',
        'disputed_aspect', 'disputed_amount_minor', 'disputed_currency', 'disputed_claimed_on',
        'verification_level', 'verification_code_hash', 'verification_expires_at', 'verification_attempts', 'verified_at',
        'recipient_email_snapshot', 'verification_resends', 'verification_window_started_at', 'verification_generation',
        'disputed_resolved_at', 'disputed_resolved_by', 'dispute_resolution_note',
    ];

    #[\Override]
    protected $hidden = ['token_hash', 'verification_code_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'acknowledged_snapshot' => 'array',
            'disputed_at' => 'datetime',
            'last_accessed_at' => 'datetime',
            'access_count' => 'integer',
            'disputed_aspect' => DisputeAspect::class,
            'disputed_amount_minor' => 'integer',
            'disputed_claimed_on' => 'date',
            'verification_level' => ShareVerificationLevel::class,
            'verification_expires_at' => 'datetime',
            'verification_attempts' => 'integer',
            'verification_resends' => 'integer',
            'verification_generation' => 'integer',
            'verification_window_started_at' => 'datetime',
            'verified_at' => 'datetime',
            'disputed_resolved_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<RecordShare>  $query
     * @return Builder<RecordShare>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function recipientMatches(string $name): bool
    {
        $expected = $this->recipient_name;
        $recipientParty = $this->recipientParty;
        if ($expected === null && $recipientParty !== null) {
            $expected = $recipientParty->display_name;
        }
        if ($expected === null || $expected === '') {
            return false;
        }

        return hash_equals($this->normalizeName($expected), $this->normalizeName($name));
    }

    public function assertRecipientName(string $name): void
    {
        $this->loadMissing('recipientParty');
        if ($this->recipient_party_id === null) {
            throw ValidationException::withMessages(['share' => 'This link is not addressed to a named recipient, so it cannot be used to respond.']);
        }
        if (! $this->recipientMatches($name)) {
            throw ValidationException::withMessages(['name' => 'Enter the name this invitation was addressed to.']);
        }
    }

    public function requireVerifiedForAcceptance(): void
    {
        if ($this->linkedAccountMatchesCurrentUser()) {
            return;
        }
        if (! $this->verification_level->isVerified()) {
            throw ValidationException::withMessages(['share' => 'Confirm the code sent to the named recipient before accepting changes. Acknowledging or reporting a claim does not verify your identity.']);
        }
        $grant = session('record_share_verified.'.$this->getKey());
        if (! is_array($grant)
            || ($grant['generation'] ?? null) !== (int) $this->verification_generation
            || ! isset($grant['expires_at'])
            || now()->greaterThanOrEqualTo(Carbon::parse((string) $grant['expires_at']))) {
            throw ValidationException::withMessages(['share' => 'Verification must be completed in this browser session before responding. A copied link alone does not carry verification.']);
        }
    }

    /**
     * A guest account linked to this invitation proves recipient email
     * ownership through its own verified account email, which must still
     * match the immutable snapshot taken at share creation.
     */
    public function linkedAccountMatchesCurrentUser(): bool
    {
        $user = auth()->user();
        if (! $user instanceof User || $this->recipient_email_snapshot === null || $this->recipient_party_id === null) {
            return false;
        }
        if (mb_strtolower(trim((string) $user->email)) !== mb_strtolower(trim($this->recipient_email_snapshot))) {
            return false;
        }

        return RecordShareAccountLink::query()
            ->where('record_share_id', $this->getKey())
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at')
            ->exists();
    }

    /** @return BelongsTo<Record, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    /** @return HasMany<RecordShareAccountLink, $this> */
    public function accountLinks(): HasMany
    {
        return $this->hasMany(RecordShareAccountLink::class, 'record_share_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<Party, $this> */
    public function recipientParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'recipient_party_id');
    }

    /** @return BelongsTo<User, $this> */
    public function disputeResolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disputed_resolved_by');
    }

    private function normalizeName(string $value): string
    {
        $collapsed = preg_replace('/\s+/', ' ', StringNormalizer::trimmed($value)) ?? '';

        return StringNormalizer::lowercase($collapsed);
    }
}
