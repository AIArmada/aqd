<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use Database\Factories\BillingEventFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $event_id
 * @property string $request_hash
 * @property int $sequence
 * @property Carbon $occurred_at
 * @property EntitlementTier $tier
 * @property EntitlementStatus $status
 * @property Carbon|null $current_period_ends_at
 * @property string|null $provider_reference
 * @property bool $applied
 * @property-read FinancialProfile $profile
 */
final class BillingEvent extends Model
{
    #[\Override]
    protected $table = 'billing_events';

    /** @use HasFactory<BillingEventFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = [
        'financial_profile_id',
        'event_id',
        'request_hash',
        'sequence',
        'occurred_at',
        'tier',
        'status',
        'current_period_ends_at',
        'provider_reference',
        'applied',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'int',
            'occurred_at' => 'datetime',
            'tier' => EntitlementTier::class,
            'status' => EntitlementStatus::class,
            'current_period_ends_at' => 'datetime',
            'applied' => 'bool',
        ];
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class, 'financial_profile_id');
    }
}
