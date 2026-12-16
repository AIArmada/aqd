<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Profiles;

use AIArmada\Addressing\Features\Geography\Api\AreaReferenceReader;
use App\Features\Aqd\Domain\Enums\MemberRole;
use App\Features\Aqd\Domain\Money\Currency;
use App\Features\Aqd\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class CreatePersonalProfile
{
    public function handle(User $user): void
    {
        $country = Config::string('aqd.defaults.country');
        $currency = Config::string('aqd.defaults.currency');
        $timezone = Config::string('aqd.defaults.timezone');
        if (! app(AreaReferenceReader::class)->countryExists($country) || ! Currency::isSupported($currency) || ! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new LogicException('Invalid aqd profile defaults.');
        }

        DB::transaction(function () use ($user, $country, $currency, $timezone): void {
            $profile = $user->financialProfiles()->create([
                'name' => 'Personal',
                'base_currency' => $currency,
                'timezone' => $timezone,
                'country_code' => $country,
            ]);
            $profile->members()->forceCreate([
                'user_id' => $user->getKey(),
                'role' => MemberRole::Owner,
                'accepted_at' => now(),
            ]);
        });
    }
}
