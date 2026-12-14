<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileEntitlement;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class SetProfileEntitlement
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function handle(FinancialProfile $profile, EntitlementTier $tier, EntitlementStatus $status, ?Carbon $currentPeriodEndsAt, ?string $providerReference, ?User $actor = null): ProfileEntitlement
    {
        return DB::transaction(function () use ($profile, $tier, $status, $currentPeriodEndsAt, $providerReference, $actor): ProfileEntitlement {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();

            $entitlement = ProfileEntitlement::query()->firstOrNew(['financial_profile_id' => $profile->getKey()]);
            $before = $entitlement->exists ? [
                'tier' => $entitlement->tier->value,
                'status' => $entitlement->status->value,
            ] : null;
            $entitlement->forceFill([
                'tier' => $tier,
                'status' => $status,
                'current_period_ends_at' => $currentPeriodEndsAt,
                'provider_reference' => $providerReference,
            ])->save();

            $this->activityLogger->record(
                $profile,
                $actor,
                $entitlement,
                'profile_entitlement_set',
                before: $before,
                after: [
                    'tier' => $tier->value,
                    'status' => $status->value,
                    'current_period_ends_at' => $currentPeriodEndsAt?->toIso8601String(),
                    'provider_reference' => $providerReference,
                ],
            );

            return $entitlement->refresh();
        });
    }
}
