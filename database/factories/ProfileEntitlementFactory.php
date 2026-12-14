<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileEntitlement;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProfileEntitlement> */
class ProfileEntitlementFactory extends Factory
{
    #[\Override]
    protected $model = ProfileEntitlement::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'financial_profile_id' => FinancialProfile::factory(),
            'tier' => EntitlementTier::Free,
            'status' => EntitlementStatus::Active,
            'current_period_ends_at' => null,
            'provider_reference' => null,
        ];
    }
}
