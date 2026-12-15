<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\RecordShareAccountLinkFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Optional association between a guest invitation and the recipient's own
 * authenticated account. It proves recipient email ownership only: it
 * grants no profile membership, no record rights beyond what the share
 * itself allows, and no balance of its own.
 *
 * @property string $record_share_id
 * @property string $record_id
 * @property string $user_id
 * @property string $recipient_party_id
 * @property string $email_snapshot
 * @property Carbon $consented_at
 * @property Carbon|null $revoked_at
 */
final class RecordShareAccountLink extends Model
{
    #[\Override]
    protected $table = 'record_share_account_links';

    /** @use HasFactory<RecordShareAccountLinkFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = [
        'record_share_id', 'record_id', 'user_id', 'recipient_party_id',
        'email_snapshot', 'consented_at', 'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'consented_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<RecordShare, $this> */
    public function share(): BelongsTo
    {
        return $this->belongsTo(RecordShare::class, 'record_share_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function recipientParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'recipient_party_id');
    }
}
