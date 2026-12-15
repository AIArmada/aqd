<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use Database\Factories\MoneyMovementFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * @property MoneyEntry $entry
 * @property MovementStatus $status
 * @property int $amount_minor
 * @property string $currency
 * @property Carbon $occurred_on
 * @property string|null $period_key
 * @property string|null $source_reference
 * @property VerificationLevel $verification_level
 * @property int|string $aggregate_count
 * @property array<string, mixed>|null $calculation
 * @property string|null $void_reason
 * @property string|null $recorded_by
 * @property-read Collection<int, Attachment> $attachments
 * @property-read Obligation $obligation
 */
final class MoneyMovement extends Model
{
    #[\Override]
    protected $table = 'money_movements';

    /** @use HasFactory<MoneyMovementFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $attributes = ['verification_level' => VerificationLevel::Unverified];

    #[\Override]
    protected $fillable = [
        'obligation_id', 'party_id', 'entry', 'amount_minor', 'currency', 'occurred_on',
        'status', 'void_reason', 'note', 'recorded_by',
        'period_key', 'source_reference', 'verification_level', 'calculation', 'linked_movement_id',
    ];

    protected function casts(): array
    {
        return [
            'entry' => MoneyEntry::class,
            'status' => MovementStatus::class,
            'verification_level' => VerificationLevel::class,
            'amount_minor' => 'integer',
            'occurred_on' => 'date',
            'calculation' => 'array',
        ];
    }

    /** @return BelongsTo<Obligation, $this> */
    public function obligation(): BelongsTo
    {
        return $this->belongsTo(Obligation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<Party, $this> */
    public function attributedParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    /** @return BelongsTo<MoneyMovement, $this> */
    public function linkedMovement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'linked_movement_id');
    }

    /** @return HasOne<MoneyMovement, $this> */
    public function linkedByMovement(): HasOne
    {
        return $this->hasOne(self::class, 'linked_movement_id');
    }

    /** @return HasMany<InstalmentAllocation, $this> */
    public function instalmentAllocations(): HasMany
    {
        return $this->hasMany(InstalmentAllocation::class);
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
