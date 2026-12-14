<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\ExchangeRates;

use App\Features\PromiseTracker\Actions\Data\SetExchangeRateData;
use App\Features\PromiseTracker\Actions\Profiles\SetExchangeRate;
use App\Features\PromiseTracker\Domain\Money\Currency;
use App\Features\PromiseTracker\Domain\Queries\ConvertedView;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

final class Index extends Component
{
    public FinancialProfile $profile;

    public string $target = '';

    public string $rateFrom = '';

    public string $rateTo = '';

    public string $rate = '';

    public string $ratedOn = '';

    public string $source = '';

    public function mount(FinancialProfile $profile): void
    {
        $this->profile = $profile;
        $this->target = (string) $profile->base_currency;
        $this->rateFrom = $this->target;
        $this->rateTo = $this->target === 'USD' ? 'MYR' : 'USD';
        $this->source = __('app.fx_user_supplied');
        $this->ratedOn = today($profile->timezone)->toDateString();
        Gate::authorize('view', $profile);
    }

    public function saveRate(SetExchangeRate $setExchangeRate): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $setExchangeRate->handle($user, $this->profile, SetExchangeRateData::fromInput([
            'from' => $this->rateFrom,
            'to' => $this->rateTo,
            'rate' => $this->rate,
            'ratedOn' => $this->ratedOn,
            'source' => $this->source,
        ]));
        $this->target = $this->rateTo;
        $this->rate = '';
    }

    public function render(ConvertedView $convertedView): View
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        abort_unless(app(ProfileAccess::class)->accessibleProfiles($user)->whereKey($this->profile->getKey())->exists(), 403);

        return view('livewire.exchange-rates.index', [
            'currencies' => Currency::codes(),
            'converted' => $convertedView->forProfile($this->profile, $this->target, $user),
            'rates' => $this->profile->exchangeRates()->latest('rated_on')->latest('created_at')->get(),
        ])->layout('layouts.app', ['title' => __('app.fx_title')]);
    }
}
