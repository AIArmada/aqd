<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\BudgetIncomeEventFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $occurred_on
 * @property int $amount_minor
 * @property string $currency
 * @property-read BudgetPeriod $budgetPeriod
 */
final class BudgetIncomeEvent extends Model
{
    #[\Override]
    protected $table = 'budget_income_events';

    /** @use HasFactory<BudgetIncomeEventFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['budget_period_id', 'occurred_on', 'amount_minor', 'currency', 'label'];

    protected function casts(): array
    {
        return ['occurred_on' => 'date', 'amount_minor' => 'integer'];
    }

    /** @return BelongsTo<BudgetPeriod, $this> */
    public function budgetPeriod(): BelongsTo
    {
        return $this->belongsTo(BudgetPeriod::class);
    }
}
