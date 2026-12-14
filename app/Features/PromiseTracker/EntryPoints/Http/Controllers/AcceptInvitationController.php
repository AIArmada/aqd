<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Profiles\AcceptInvitation;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\Models\ProfileInvite;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

final class AcceptInvitationController
{
    public function show(string $token): View
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->hasVerifiedEmail(), 403);
        $invite = ProfileInvite::query()->with('profile')
            ->where('token_hash', hash('sha256', $token))
            ->where('email', StringNormalizer::lowercase($user->email))
            ->firstOrFail();

        abort_unless($invite->isUsable()
            && ! $invite->profile->is_archived
            && $invite->profile->owner_user_id !== $user->getKey()
            && $invite->role !== MemberRole::Owner
            && ! $invite->profile->members()->where('user_id', $user->getKey())->whereNotNull('accepted_at')->whereNull('revoked_at')->exists(), 404);

        return view('invitations.show', ['invite' => $invite, 'token' => $token]);
    }

    public function accept(string $token, AcceptInvitation $acceptInvitation): RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $member = $acceptInvitation->handle($user, $token);

        return redirect()->route('promises.index', ['profile' => $member->profile_id]);
    }
}
