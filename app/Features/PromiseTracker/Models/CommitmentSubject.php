<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\CommitmentSubjectFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $completed_at
 */
final class CommitmentSubject extends Model
{
    #[\Override]
    protected $table = 'commitment_subjects';

    /** @use HasFactory<CommitmentSubjectFactory> */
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
    protected $fillable = ['obligation_id', 'done_criteria', 'completed_at', 'completion_note'];

    protected function casts(): array
    {
        return ['completed_at' => 'datetime'];
    }

    /** @return BelongsTo<Obligation, $this> */
    public function obligation(): BelongsTo
    {
        return $this->belongsTo(Obligation::class, 'obligation_id');
    }
}
