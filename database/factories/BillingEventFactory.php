<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use App\Features\PromiseTracker\Models\BillingEvent;
use App\Features\PromiseTracker\Models\FinancialProfile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<BillingEvent> */
class BillingEventFactory extends Factory
{
    #[\Override]
    protected $model = BillingEvent::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'financial_profile_id' => FinancialProfile::factory(),
            'event_id' => 'evt-'.Str::uuid(),
            'request_hash' => hash('sha256', Str::random(32)),
            'sequence' => 1,
            'occurred_at' => now(),
            'tier' => EntitlementTier::Plus,
            'status' => EntitlementStatus::Active,
            'current_period_ends_at' => now()->addDays(30),
            'provider_reference' => 'sub_factory',
            'applied' => true,
        ];
    }
}
