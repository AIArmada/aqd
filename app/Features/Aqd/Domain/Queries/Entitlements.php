<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Queries;

use App\Features\Aqd\Domain\Enums\EntitlementStatus;
use App\Features\Aqd\Domain\Enums\EntitlementTier;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\ProfileEntitlement;

final readonly class Entitlements
{
    /**
     * @return array{tier: EntitlementTier, status: EntitlementStatus, entitled: bool, paid: bool, current_period_ends_at: ?string}
     */
    public function forProfile(FinancialProfile $profile): array
    {
        $entitlement = ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->first();

        if ($entitlement === null) {
            return [
                'tier' => EntitlementTier::Free,
                'status' => EntitlementStatus::Active,
                'entitled' => true,
                'paid' => false,
                'current_period_ends_at' => null,
            ];
        }

        $tier = $entitlement->effectiveTier();

        return [
            'tier' => $tier,
            'status' => $entitlement->status,
            'entitled' => $entitlement->isEntitled(),
            'paid' => $tier->isPaid(),
            'current_period_ends_at' => $entitlement->current_period_ends_at?->toIso8601String(),
        ];
    }

    public function effectiveTier(FinancialProfile $profile): EntitlementTier
    {
        return $this->forProfile($profile)['tier'];
    }
}
