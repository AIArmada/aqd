<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Profiles;

use App\Features\PromiseTracker\Actions\Data\UpdateFinancialProfileData;
use App\Features\PromiseTracker\Actions\Profiles\UpdateFinancialProfile;
use App\Features\PromiseTracker\Domain\Geography\Country;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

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
        session()->flash('profile-settings-saved', __('app.profile_settings_saved'));
    }

    public function render(): View
    {
        Gate::authorize('update', $this->profile);

        return view('livewire.profiles.settings', ['timezones' => timezone_identifiers_list(), 'countries' => Country::options(app()->getLocale())])
            ->layout('layouts.app', ['title' => __('app.profile_settings_title')]);
    }
}
