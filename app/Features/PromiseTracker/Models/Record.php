<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use Database\Factories\RecordFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * @property RecordVisibility $visibility
 * @property-read FinancialProfile $profile
 */
final class Record extends Model
{
    #[\Override]
    protected $table = 'records';

    /** @use HasFactory<RecordFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['title', 'note', 'is_archived', 'is_handover_shared', 'created_by', 'visibility'];

    protected function casts(): array
    {
        return [
            'is_archived' => 'boolean',
            'is_handover_shared' => 'boolean',
            'visibility' => RecordVisibility::class,
        ];
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class);
    }

    /** @return HasMany<RecordParty, $this> */
    public function partyLinks(): HasMany
    {
        return $this->hasMany(RecordParty::class);
    }

    /** @return HasManyThrough<Party, RecordParty, $this> */
    public function counterparties(): HasManyThrough
    {
        return $this->hasManyThrough(Party::class, RecordParty::class, 'record_id', 'id', 'id', 'party_id')
            ->where('record_parties.role', PartyRole::Counterparty->value);
    }

    /** @return HasMany<Obligation, $this> */
    public function obligations(): HasMany
    {
        return $this->hasMany(Obligation::class)->oldest('created_at')->oldest('id');
    }

    /** @return HasMany<RecordShare, $this> */
    public function shares(): HasMany
    {
        return $this->hasMany(RecordShare::class);
    }

    /** @return HasMany<RecordProposal, $this> */
    public function proposals(): HasMany
    {
        return $this->hasMany(RecordProposal::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function hasConfirmedMovements(): bool
    {
        return $this->obligations()
            ->whereHas('moneyMovements', fn (Builder $query): Builder => $query->where('status', MovementStatus::Confirmed->value))
            ->exists()
            || $this->obligations()
                ->whereHas('quantityReturns', fn (Builder $query): Builder => $query->where('status', MovementStatus::Confirmed->value))
                ->exists();
    }

    public function canBeDeleted(): bool
    {
        if ($this->hasConfirmedMovements()) {
            return false;
        }

        if ($this->obligations()
            ->whereHas('moneyMovements', fn (Builder $query): Builder => $query->where('status', MovementStatus::Voided->value))
            ->exists()
            || $this->obligations()->whereHas('quantityReturns')->exists()
            || $this->obligations()->whereHas('commitmentSubject', fn (Builder $query): Builder => $query->whereNotNull('completed_at'))->exists()
            || ActivityEntry::query()->where('profile_id', $this->profile_id)
                ->where('subject_type', (new CommitmentSubject)->getMorphClass())
                ->whereIn('subject_id', $this->obligations()->reorder()->select('id'))
                ->whereIn('action', ['commitment_completed', 'commitment_reopened'])->exists()
            || $this->shares()->where(fn (Builder $query): Builder => $query->whereNotNull('acknowledged_at')->orWhereNotNull('disputed_at'))->exists()) {
            return false;
        }

        return ! $this->hasAnyAttachments();
    }

    private function hasAnyAttachments(): bool
    {
        return $this->attachments()->exists()
            || $this->obligations()->whereHas('attachments')->exists()
            || $this->obligations()->whereHas('moneyMovements', fn (Builder $query): Builder => $query->whereHas('attachments'))->exists()
            || $this->obligations()->whereHas('quantityReturns', fn (Builder $query): Builder => $query->whereHas('attachments'))->exists();
    }
}
