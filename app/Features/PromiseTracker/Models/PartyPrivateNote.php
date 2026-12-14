<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\PartyPrivateNoteFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $note
 * @property string $party_label
 */
final class PartyPrivateNote extends Model
{
    #[\Override]
    protected $table = 'party_private_notes';

    /** @use HasFactory<PartyPrivateNoteFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['party_id', 'user_id', 'party_label', 'note'];

    #[\Override]
    protected $hidden = ['party_label', 'note'];

    protected function casts(): array
    {
        return ['party_label' => 'encrypted', 'note' => 'encrypted'];
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
