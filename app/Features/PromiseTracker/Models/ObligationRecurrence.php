<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\DueAdjustment;
use App\Features\PromiseTracker\Domain\Enums\RecurrenceFrequency;
use Database\Factories\ObligationRecurrenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property RecurrenceFrequency $frequency
 * @property DueAdjustment $due_adjustment
 * @property Carbon $start_on
 * @property Carbon|null $end_on
 * @property-read Obligation $obligation
 */
final class ObligationRecurrence extends Model
{
    #[\Override]
    protected $table = 'obligation_recurrences';

    /** @use HasFactory<ObligationRecurrenceFactory> */
    use HasFactory;

    #[\Override]
    protected $primaryKey = 'obligation_id';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    #[\Override]
    protected $fillable = ['obligation_id', 'frequency', 'interval_count', 'due_adjustment', 'occurrence_amount_minor', 'currency', 'start_on', 'end_on', 'generated_through_sequence'];

    protected function casts(): array
    {
        return [
            'frequency' => RecurrenceFrequency::class,
            'due_adjustment' => DueAdjustment::class,
            'interval_count' => 'integer',
            'occurrence_amount_minor' => 'integer',
            'start_on' => 'date',
            'end_on' => 'date',
            'generated_through_sequence' => 'integer',
        ];
    }

    /** @return BelongsTo<Obligation, $this> */
    public function obligation(): BelongsTo
    {
        return $this->belongsTo(Obligation::class);
    }
}
