<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Actions\Data\SetExchangeRateData;
use App\Features\PromiseTracker\Models\ExchangeRate;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class SetExchangeRate
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function handle(User $user, FinancialProfile $profile, SetExchangeRateData $data): ExchangeRate
    {
        Gate::forUser($user)->authorize('update', $profile);

        return DB::transaction(function () use ($user, $profile, $data): ExchangeRate {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('update', $profile);

            $existing = ExchangeRate::query()
                ->where('profile_id', $profile->getKey())
                ->where('from_currency', $data->from)
                ->where('to_currency', $data->to)
                ->where('rated_on', $data->ratedOn)
                ->lockForUpdate()
                ->first();

            $before = $existing === null ? null : [
                'from' => $existing->from_currency,
                'to' => $existing->to_currency,
                'rate' => (string) $existing->rate,
                'rated_on' => $existing->rated_on->toDateString(),
                'source' => $existing->source,
            ];

            if ($existing === null) {
                $rate = ExchangeRate::query()->create([
                    'profile_id' => $profile->getKey(),
                    'from_currency' => $data->from,
                    'to_currency' => $data->to,
                    'rated_on' => $data->ratedOn,
                    'rate' => $data->rate,
                    'source' => $data->source,
                ]);
            } else {
                $existing->forceFill([
                    'rate' => $data->rate,
                    'source' => $data->source,
                ])->save();
                $rate = $existing;
            }

            $rate->refresh();
            $this->activityLogger->record($profile, $user, $rate, 'exchange_rate_saved', before: $before, after: [
                'from' => $rate->from_currency,
                'to' => $rate->to_currency,
                'rate' => (string) $rate->rate,
                'rated_on' => $rate->rated_on->toDateString(),
                'source' => $rate->source,
            ]);

            return $rate;
        });
    }
}
