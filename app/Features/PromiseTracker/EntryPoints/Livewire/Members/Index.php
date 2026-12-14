<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Members;

use App\Features\PromiseTracker\Actions\Data\ChangeMemberRoleData;
use App\Features\PromiseTracker\Actions\Data\InviteMemberData;
use App\Features\PromiseTracker\Actions\Profiles\CancelInvitation;
use App\Features\PromiseTracker\Actions\Profiles\CancelWorkspaceOwnership;
use App\Features\PromiseTracker\Actions\Profiles\ChangeMemberRole;
use App\Features\PromiseTracker\Actions\Profiles\InviteMember;
use App\Features\PromiseTracker\Actions\Profiles\OfferWorkspaceOwnership;
use App\Features\PromiseTracker\Actions\Profiles\RemoveMember;
use App\Features\PromiseTracker\Concerns\PasswordValidationRules;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileOwnershipOffer;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class Index extends Component
{
    use PasswordValidationRules;

    public FinancialProfile $profile;

    public string $ownershipPassword = '';

    public string $ownershipRecipient = '';

    public string $email = '';

    public string $role = MemberRole::Viewer->value;

    #[Locked]
    public ?string $latestInvitationLink = null;

    public function mount(FinancialProfile $profile): void
    {
        $this->profile = $profile;
        Gate::authorize('manageMembers', $profile);
    }

    public function invite(InviteMember $inviteMember): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $invite = $inviteMember->handle($user, $this->profile, InviteMemberData::fromInput(['email' => $this->email, 'role' => $this->role]));
        $this->latestInvitationLink = route('invitations.show', ['token' => $invite->getAttribute('token')]);
        $this->reset(['email']);
    }

    public function cancelInvitation(string $inviteId, CancelInvitation $cancel): void
    {
        Gate::authorize('manageMembers', $this->profile);
        abort_unless(Str::isUuid($inviteId), 404);
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $cancel->handle($user, $this->profile, $inviteId);
        $this->reset('latestInvitationLink');
    }

    public function changeRole(string $memberId, string $role, ChangeMemberRole $changeMemberRole): void
    {
        Gate::authorize('manageMembers', $this->profile);
        abort_unless(Str::isUuid($memberId), 404);
        $member = $this->profile->members()->whereKey($memberId)->firstOrFail();
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $changeMemberRole->handle($user, $member, ChangeMemberRoleData::fromInput(['role' => $role]));
    }

    public function remove(string $memberId, RemoveMember $removeMember): void
    {
        Gate::authorize('manageMembers', $this->profile);
        abort_unless(Str::isUuid($memberId), 404);
        $member = $this->profile->members()->whereKey($memberId)->firstOrFail();
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $removeMember->handle($user, $member);
    }

    public function offerOwnership(OfferWorkspaceOwnership $offer): void
    {
        try {
            $this->validate(['ownershipPassword' => $this->currentPasswordRules()]);
            $user = Auth::user();
            abort_unless($user instanceof User, 401);
            abort_unless(Str::isUuid($this->ownershipRecipient), 404);
            $offer->handle($user, $this->profile, $this->ownershipRecipient);
        } finally {
            $this->reset('ownershipPassword');
        }
        $this->reset('ownershipRecipient');
    }

    public function cancelOwnership(string $offerId, CancelWorkspaceOwnership $cancel): void
    {
        try {
            $this->validate(['ownershipPassword' => $this->currentPasswordRules()]);
            $user = Auth::user();
            abort_unless($user instanceof User, 401);
            abort_unless(Str::isUuid($offerId), 404);
            $offer = ProfileOwnershipOffer::query()->where('profile_id', $this->profile->getKey())->whereKey($offerId)->firstOrFail();
            $cancel->handle($user, $offer->getKey());
        } finally {
            $this->reset('ownershipPassword');
        }
    }

    public function render(): View
    {
        Gate::authorize('manageMembers', $this->profile);

        return view('livewire.members.index', [
            'members' => $this->profile->members()->with('user')->whereNull('revoked_at')->get(),
            'pendingInvitations' => $this->profile->invites()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->latest()->get(),
            'ownershipOffer' => ProfileOwnershipOffer::query()->where('profile_id', $this->profile->getKey())->with('recipient.user')->first(),
        ])
            ->layout('layouts.app', ['title' => __('app.members_title')]);
    }
}
