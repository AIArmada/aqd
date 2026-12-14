<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use Database\Factories\RecordPartyFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property PartyRole $role
 * @property-read Party|null $party
 * @property-read Record $record
 */
final class RecordParty extends Model
{
    #[\Override]
    protected $table = 'record_parties';

    /** @use HasFactory<RecordPartyFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['record_id', 'party_id', 'role', 'is_primary'];

    protected function casts(): array
    {
        return ['role' => PartyRole::class, 'is_primary' => 'boolean'];
    }

    /** @return BelongsTo<Record, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
