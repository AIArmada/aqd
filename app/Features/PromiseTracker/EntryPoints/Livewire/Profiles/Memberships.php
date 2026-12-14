<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Profiles;

use App\Features\PromiseTracker\Actions\Profiles\RemoveMember;
use App\Features\PromiseTracker\Concerns\PasswordValidationRules;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Component;

final class Memberships extends Component
{
    use PasswordValidationRules;

    public string $password = '';

    public function leave(string $membershipId, RemoveMember $remove): void
    {
        $this->validate(['password' => $this->currentPasswordRules()]);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless(Str::isUuid($membershipId), 404);
        $member = $this->memberships($user)->whereKey($membershipId)->firstOrFail();
        $remove->handle($user, $member);
        $this->reset('password');
        session()->flash('workspace-left', __('app.workspace_leave_complete'));
    }

    public function render(): View
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return view('livewire.profiles.memberships', ['memberships' => $this->memberships($user)->with('profile')->get()])
            ->layout('layouts.app', ['title' => __('app.workspace_memberships')]);
    }

    /** @return Builder<ProfileMember> */
    private function memberships(User $user): Builder
    {
        return ProfileMember::query()->where('user_id', $user->getKey())
            ->whereNotNull('accepted_at')
            ->whereNull('revoked_at')
            ->whereHas('profile', fn (Builder $profiles): Builder => $profiles->where('owner_user_id', '!=', $user->getKey()))
            ->orderBy('created_at');
    }
}
