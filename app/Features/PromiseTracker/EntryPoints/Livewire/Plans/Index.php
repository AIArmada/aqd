<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Plans;

use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

final class Index extends Component
{
    public FinancialProfile $profile;

    public string $startsOn = '';

    public string $endsOn = '';

    public string $income = '';

    public string $essentials = '';

    public string $reserve = '';

    public string $currency = '';

    public function mount(FinancialProfile $profile): void
    {
        $this->profile = $profile;
        $today = today($profile->timezone);
        $this->startsOn = $today->toDateString();
        $this->endsOn = $today->addDays(30)->toDateString();
        $this->currency = (string) $profile->base_currency;
        Gate::authorize('view', $profile);
    }

    public function createPeriod(CreateBudgetPeriod $createBudgetPeriod): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $period = $createBudgetPeriod->handle($user, $this->profile, CreateBudgetPeriodData::fromInput([
            'startsOn' => $this->startsOn,
            'endsOn' => $this->endsOn,
            'income' => $this->income,
            'essentials' => $this->essentials,
            'reserve' => $this->reserve,
            'currency' => $this->currency,
        ]));
        $this->redirectRoute('plans.show', ['profile' => $this->profile, 'budgetPeriod' => $period], navigate: true);
    }

    public function render(): View
    {
        Gate::authorize('view', $this->profile);

        return view('livewire.plans.index', [
            'periods' => $this->profile->budgetPeriods()->latest('starts_on')->get(),
        ])->layout('layouts.app', ['title' => __('plans.title')]);
    }
}
