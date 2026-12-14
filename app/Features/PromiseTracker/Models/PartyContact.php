<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\PartyContactFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read Party $party
 */
final class PartyContact extends Model
{
    #[\Override]
    protected $table = 'party_contacts';

    /** @use HasFactory<PartyContactFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['party_id', 'label', 'value', 'is_primary', 'created_by'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
