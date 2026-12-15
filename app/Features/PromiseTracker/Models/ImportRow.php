<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use Database\Factories\ImportRowFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property ImportRowStatus $status
 * @property string|null $suggested_entry
 * @property Carbon|null $occurred_on
 * @property array<int, string> $unknown_fields
 * @property array<int, string> $allocated_movement_ids
 * @property array<string, string> $field_provenance
 * @property string|null $original_path
 * @property QuarantineStatus $original_quarantine_status
 * @property string|null $amount_major
 * @property-read ImportBatch $batch
 */
final class ImportRow extends Model
{
    #[\Override]
    protected $table = 'import_rows';

    /** @use HasFactory<ImportRowFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = [
        'import_batch_id', 'occurred_on', 'amount_minor', 'currency', 'description', 'status',
        'source', 'external_reference', 'row_hash', 'confidence_bps', 'unknown_fields', 'party_name', 'direction', 'locale',
        'suggested_obligation_id', 'suggested_entry', 'matched_movement_id', 'allocated_movement_ids', 'field_provenance', 'original_path', 'original_quarantine_status', 'amount_major',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date',
            'amount_minor' => 'integer',
            'confidence_bps' => 'integer',
            'unknown_fields' => 'array',
            'allocated_movement_ids' => 'array',
            'field_provenance' => 'array',
            'original_quarantine_status' => QuarantineStatus::class,
            'status' => ImportRowStatus::class,
        ];
    }

    /** @return BelongsTo<ImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    /** @return BelongsTo<Obligation, $this> */
    public function suggestedObligation(): BelongsTo
    {
        return $this->belongsTo(Obligation::class, 'suggested_obligation_id');
    }

    /** @return BelongsTo<MoneyMovement, $this> */
    public function matchedMovement(): BelongsTo
    {
        return $this->belongsTo(MoneyMovement::class, 'matched_movement_id');
    }
}
