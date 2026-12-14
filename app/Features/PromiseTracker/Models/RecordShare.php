<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\RecordShareFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 * @property string|null $acknowledged_hash
 * @property array<string, mixed>|null $acknowledged_snapshot
 * @property Carbon|null $acknowledged_at
 * @property Carbon|null $disputed_at
 * @property-read Record $record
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
    ];

    #[\Override]
    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'acknowledged_snapshot' => 'array',
            'disputed_at' => 'datetime',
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

    /** @return BelongsTo<Record, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
