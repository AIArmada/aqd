<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\ExchangeRateFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $rate
 * @property Carbon $rated_on
 */
final class ExchangeRate extends Model
{
    #[\Override]
    protected $table = 'exchange_rates';

    /** @use HasFactory<ExchangeRateFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['profile_id', 'from_currency', 'to_currency', 'rate', 'rated_on', 'source'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:8', 'rated_on' => 'date'];
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class);
    }
}
