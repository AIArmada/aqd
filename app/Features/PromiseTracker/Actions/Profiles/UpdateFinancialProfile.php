<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Actions\Data\UpdateFinancialProfileData;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class UpdateFinancialProfile
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function handle(User $user, FinancialProfile $profile, UpdateFinancialProfileData $data): FinancialProfile
    {
        Gate::forUser($user)->authorize('update', $profile);

        return DB::transaction(function () use ($user, $profile, $data): FinancialProfile {
            $lockedProfile = FinancialProfile::query()
                ->whereKey($profile->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            Gate::forUser($user)->authorize('update', $lockedProfile);

            $before = [
                'name' => $lockedProfile->name,
                'timezone' => $lockedProfile->timezone,
                'country_code' => $lockedProfile->country_code,
                'interest_free_mode' => $lockedProfile->interest_free_mode,
                'show_hijri' => $lockedProfile->show_hijri,
            ];
            $lockedProfile->forceFill([
                'name' => $data->name,
                'timezone' => $data->timezone,
                'country_code' => $data->countryCodeProvided ? $data->countryCode : $lockedProfile->country_code,
                'interest_free_mode' => $data->interestFreeModeProvided ? $data->interestFreeMode : $lockedProfile->interest_free_mode,
                'show_hijri' => $data->showHijriProvided ? $data->showHijri : $lockedProfile->show_hijri,
            ])->save();
            $this->activityLogger->record(
                $lockedProfile,
                $user,
                $lockedProfile,
                'financial_profile_updated',
                before: $before,
                after: [
                    'name' => $lockedProfile->name,
                    'timezone' => $lockedProfile->timezone,
                    'country_code' => $lockedProfile->country_code,
                    'interest_free_mode' => $lockedProfile->interest_free_mode,
                    'show_hijri' => $lockedProfile->show_hijri,
                ],
            );

            return $lockedProfile->refresh();
        });
    }
}
