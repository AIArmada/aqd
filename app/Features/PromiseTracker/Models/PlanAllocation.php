<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Database\Factories\PlanAllocationFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read RepaymentPlan $repaymentPlan
 * @property-read Obligation $obligation
 */
final class PlanAllocation extends Model
{
    #[\Override]
    protected $table = 'plan_allocations';

    /** @use HasFactory<PlanAllocationFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['repayment_plan_id', 'obligation_id', 'planned_minor'];

    protected function casts(): array
    {
        return ['planned_minor' => 'integer'];
    }

    /** @return BelongsTo<RepaymentPlan, $this> */
    public function repaymentPlan(): BelongsTo
    {
        return $this->belongsTo(RepaymentPlan::class);
    }

    /** @return BelongsTo<Obligation, $this> */
    public function obligation(): BelongsTo
    {
        return $this->belongsTo(Obligation::class);
    }
}
