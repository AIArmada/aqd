<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\QuantitySubjectFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $name
 * @property string $total
 * @property string $unit
 * @property bool $is_fractionable
 */
final class QuantitySubject extends Model
{
    #[\Override]
    protected $table = 'quantity_subjects';

    /** @use HasFactory<QuantitySubjectFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $primaryKey = 'obligation_id';

    #[\Override]
    protected $keyType = 'string';

    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $fillable = ['obligation_id', 'name', 'total', 'unit', 'is_fractionable'];

    protected function casts(): array
    {
        return ['total' => 'decimal:4', 'is_fractionable' => 'boolean'];
    }

    /** @return BelongsTo<Obligation, $this> */
    public function obligation(): BelongsTo
    {
        return $this->belongsTo(Obligation::class, 'obligation_id');
    }

    /** @return HasMany<QuantityReturn, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(QuantityReturn::class, 'obligation_id', 'obligation_id');
    }
}
