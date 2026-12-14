<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\MoneySubjectFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MoneySubject extends Model
{
    #[\Override]
    protected $table = 'money_subjects';

    /** @use HasFactory<MoneySubjectFactory> */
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
    protected $fillable = ['obligation_id', 'currency'];

    /** @return BelongsTo<Obligation, $this> */
    public function obligation(): BelongsTo
    {
        return $this->belongsTo(Obligation::class, 'obligation_id');
    }
}
