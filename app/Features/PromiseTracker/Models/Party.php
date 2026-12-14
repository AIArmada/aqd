<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use Database\Factories\PartyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * @property PartyKind $kind
 * @property PartyStatus $status
 * @property-read FinancialProfile $profile
 */
final class Party extends Model
{
    #[\Override]
    protected $table = 'parties';

    /** @use HasFactory<PartyFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['profile_id', 'private_owner_id', 'kind', 'display_name', 'status'];

    protected function casts(): array
    {
        return ['kind' => PartyKind::class, 'status' => PartyStatus::class];
    }

    /**
     * @param  Builder<Party>  $query
     * @return Builder<Party>
     */
    public function scopeInNamespace(Builder $query, ?string $privateOwnerId): Builder
    {
        return $privateOwnerId === null
            ? $query->whereNull('private_owner_id')
            : $query->where('private_owner_id', $privateOwnerId);
    }

    /**
     * @param  Builder<Party>  $query
     * @return Builder<Party>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $scope): Builder => $scope->whereNull('private_owner_id')->orWhere('private_owner_id', $user->getKey()));
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class);
    }

    /** @return HasMany<RecordParty, $this> */
    public function recordParties(): HasMany
    {
        return $this->hasMany(RecordParty::class);
    }

    /** @return HasMany<ObligationShare, $this> */
    public function obligationShares(): HasMany
    {
        return $this->hasMany(ObligationShare::class);
    }

    /** @return HasManyThrough<Record, RecordParty, $this> */
    public function records(): HasManyThrough
    {
        return $this->hasManyThrough(Record::class, RecordParty::class, 'party_id', 'id', 'id', 'record_id');
    }

    /** @return HasMany<PartyContact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(PartyContact::class);
    }

    /** @return HasMany<PaymentDestination, $this> */
    public function paymentDestinations(): HasMany
    {
        return $this->hasMany(PaymentDestination::class);
    }

    /** @return HasMany<PartyRelationship, $this> */
    public function relationshipsFrom(): HasMany
    {
        return $this->hasMany(PartyRelationship::class, 'from_party_id');
    }

    /** @return HasMany<PartyRelationship, $this> */
    public function relationshipsTo(): HasMany
    {
        return $this->hasMany(PartyRelationship::class, 'to_party_id');
    }

    public function displayName(): string
    {
        return $this->display_name;
    }
}
