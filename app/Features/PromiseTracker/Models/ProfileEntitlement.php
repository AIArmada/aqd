<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use Database\Factories\ProfileEntitlementFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property EntitlementTier $tier
 * @property EntitlementStatus $status
 * @property Carbon|null $current_period_ends_at
 * @property-read FinancialProfile $profile
 */
final class ProfileEntitlement extends Model
{
    #[\Override]
    protected $table = 'profile_entitlements';

    /** @use HasFactory<ProfileEntitlementFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    protected $fillable = ['financial_profile_id', 'tier', 'status', 'current_period_ends_at', 'provider_reference'];

    protected function casts(): array
    {
        return [
            'tier' => EntitlementTier::class,
            'status' => EntitlementStatus::class,
            'current_period_ends_at' => 'datetime',
        ];
    }

    public function isEntitled(): bool
    {
        if (! $this->status->isEntitled()) {
            return false;
        }

        return $this->current_period_ends_at === null || $this->current_period_ends_at->isFuture();
    }

    public function effectiveTier(): EntitlementTier
    {
        return $this->isEntitled() ? $this->tier : EntitlementTier::Free;
    }

    /** @return BelongsTo<FinancialProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(FinancialProfile::class, 'financial_profile_id');
    }
}
