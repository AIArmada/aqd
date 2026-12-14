<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\PartyRelationshipKind;
use Database\Factories\PartyRelationshipFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property PartyRelationshipKind $kind * @property-read FinancialProfile $profile
 * @property-read Party $fromParty
 * @property-read Party $toParty
 */
final class PartyRelationship extends Model
{
    #[\Override]
    protected $table = 'party_relationships';

    /** @use HasFactory<PartyRelationshipFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['profile_id', 'from_party_id', 'to_party_id', 'kind', 'created_by'];

    protected function casts(): array
    {
        return ['kind' => PartyRelationshipKind::class];
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function fromParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'from_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function toParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'to_party_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
