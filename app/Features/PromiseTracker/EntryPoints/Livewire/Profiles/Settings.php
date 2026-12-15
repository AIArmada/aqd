<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Profiles;

use AIArmada\Addressing\Features\Geography\Api\AreaReferenceReader;
use App\Features\PromiseTracker\Actions\Data\UpdateFinancialProfileData;
use App\Features\PromiseTracker\Actions\Profiles\UpdateFinancialProfile;
use App\Features\PromiseTracker\Domain\Billing\BillingProvider;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use App\Features\PromiseTracker\Domain\Queries\Entitlements;
use App\Features\PromiseTracker\Domain\Queries\ProductMetrics;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Locale;

final class Settings extends Component
{
    public FinancialProfile $profile;

    public string $name = '';

    public string $timezone = 'UTC';

    public string $countryCode = '';

    public bool $interestFreeMode = true;

    public bool $showHijri = false;

    public function mount(FinancialProfile $profile): void
    {
        $this->profile = $profile;
        Gate::authorize('update', $profile);
        $this->name = $profile->name;
        $this->timezone = $profile->timezone;
        $this->countryCode = $profile->country_code ?? '';
        $this->interestFreeMode = $profile->interest_free_mode;
        $this->showHijri = $profile->show_hijri;
    }

    public function save(UpdateFinancialProfile $updateFinancialProfile): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        $this->profile = $updateFinancialProfile->handle(
            $user,
            $this->profile,
            UpdateFinancialProfileData::fromInput([
                'name' => $this->name,
                'timezone' => $this->timezone,
                'countryCode' => $this->countryCode === '' ? null : $this->countryCode,
                'interestFreeMode' => $this->interestFreeMode,
                'showHijri' => $this->showHijri,
            ]),
        );
        $this->resetValidation();
        session()->flash('profile-settings-saved', __('app.profile_settings_saved'));
    }

    public function render(Entitlements $entitlements, ProductMetrics $productMetrics, BillingProvider $billingProvider): View
    {
        Gate::authorize('update', $this->profile);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        $countries = [];
        foreach (app(AreaReferenceReader::class)->countryCodes() as $code) {
            $countries[$code] = Locale::getDisplayRegion('und_'.$code, app()->getLocale()) ?: $code;
        }
        asort($countries, SORT_NATURAL | SORT_FLAG_CASE);

        return view('livewire.profiles.settings', [
            'timezones' => timezone_identifiers_list(),
            'countries' => $countries,
            'entitlement' => $entitlements->forProfile($this->profile),
            'planTiers' => EntitlementTier::cases(),
            'billingConfigured' => $billingProvider->isConfigured(),
            'metrics' => $productMetrics->forProfile($this->profile, $user),
        ])
            ->layout('layouts.app', ['title' => __('app.profile_settings_title')]);
    }
}
