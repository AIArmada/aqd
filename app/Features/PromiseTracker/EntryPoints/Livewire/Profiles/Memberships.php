<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Profiles;

use App\Features\PromiseTracker\Actions\Profiles\AcceptWorkspaceOwnership;
use App\Features\PromiseTracker\Actions\Profiles\CancelWorkspaceOwnership;
use App\Features\PromiseTracker\Actions\Profiles\RemoveMember;
use App\Features\PromiseTracker\Concerns\PasswordValidationRules;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\ProfileOwnershipOffer;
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
        try {
            $this->validate(['password' => $this->currentPasswordRules()]);
            $user = Auth::user();
            abort_unless($user instanceof User, 401);
            abort_unless(Str::isUuid($membershipId), 404);
            $member = $this->memberships($user)->whereKey($membershipId)->firstOrFail();
            $remove->handle($user, $member);
        } finally {
            $this->reset('password');
        }
        session()->flash('workspace-left', __('app.workspace_leave_complete'));
    }

    public function acceptOwnership(string $offerId, AcceptWorkspaceOwnership $accept): void
    {
        try {
            $this->validate(['password' => $this->currentPasswordRules()]);
            $user = Auth::user();
            abort_unless($user instanceof User, 401);
            abort_unless(Str::isUuid($offerId), 404);
            $profile = $accept->handle($user, $offerId);
        } finally {
            $this->reset('password');
        }
        $this->redirectRoute('today.index', ['profile' => $profile], navigate: true);
    }

    public function declineOwnership(string $offerId, CancelWorkspaceOwnership $cancel): void
    {
        try {
            $this->validate(['password' => $this->currentPasswordRules()]);
            $user = Auth::user();
            abort_unless($user instanceof User, 401);
            abort_unless(Str::isUuid($offerId), 404);
            $offer = ProfileOwnershipOffer::query()->whereKey($offerId)->whereIn('recipient_member_id', $this->memberships($user)->select('id'))->firstOrFail();
            $cancel->handle($user, $offer->getKey());
        } finally {
            $this->reset('password');
        }
    }

    public function render(): View
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return view('livewire.profiles.memberships', [
            'memberships' => $this->memberships($user)->with('profile')->get(),
            'ownershipOffers' => ProfileOwnershipOffer::query()->whereIn('recipient_member_id', $this->memberships($user)->select('id'))->where('expires_at', '>', now())->get()->keyBy('recipient_member_id'),
        ])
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
