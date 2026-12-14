<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Profiles;

use App\Features\PromiseTracker\Actions\Data\CreateApiTokenData;
use App\Features\PromiseTracker\Actions\Profiles\CreateApiToken;
use App\Features\PromiseTracker\Actions\Profiles\RevokeApiToken;
use App\Features\PromiseTracker\Domain\Enums\ApiTokenAbility;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class Tokens extends Component
{
    public FinancialProfile $profile;

    public string $name = '';

    /** @var list<string> */
    public array $abilities = [ApiTokenAbility::Read->value, ApiTokenAbility::Write->value];

    #[Locked]
    public ?string $latestPlainToken = null;

    public function mount(FinancialProfile $profile): void
    {
        $this->profile = $profile;
        Gate::authorize('update', $profile);
    }

    public function createToken(CreateApiToken $createApiToken): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        $token = $createApiToken->handle($user, $this->profile, CreateApiTokenData::fromInput([
            'name' => $this->name,
            'abilities' => $this->abilities,
        ]));
        $this->latestPlainToken = (string) $token->getAttribute('plain_token');
        $this->reset('name');
    }

    public function revoke(string $tokenId, RevokeApiToken $revokeApiToken): void
    {
        Gate::authorize('update', $this->profile);
        abort_unless(Str::isUuid($tokenId), 404);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $token = $this->profile->apiTokens()->whereKey($tokenId)->firstOrFail();
        $revokeApiToken->handle($user, $this->profile, $token);
        $this->latestPlainToken = null;
    }

    public function render(): View
    {
        Gate::authorize('update', $this->profile);

        return view('livewire.profiles.tokens', [
            'tokens' => $this->profile->apiTokens()->latest()->get(),
            'abilityOptions' => ApiTokenAbility::cases(),
        ])->layout('layouts.app', ['title' => __('app.token_title')]);
    }
}
