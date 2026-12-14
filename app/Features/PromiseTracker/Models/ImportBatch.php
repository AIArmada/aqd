<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\ImportBatchFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read FinancialProfile $profile
 */
final class ImportBatch extends Model
{
    #[\Override]
    protected $table = 'import_batches';

    /** @use HasFactory<ImportBatchFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['profile_id', 'created_by', 'source_hash', 'source', 'filename', 'row_count'];

    protected function casts(): array
    {
        return ['row_count' => 'integer'];
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class);
    }

    /** @return HasMany<ImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class);
    }
}
