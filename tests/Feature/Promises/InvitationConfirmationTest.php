<?php

use App\Features\PromiseTracker\Actions\Data\InviteMemberData;
use App\Features\PromiseTracker\Actions\Profiles\InviteMember;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\EntryPoints\Livewire\Members\Index;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('opening an invitation does not join a workspace and only the verified recipient can accept it', function () {
    $owner = User::factory()->create();
    $recipient = User::factory()->create();
    $stranger = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $invite = app(InviteMember::class)->handle($owner, $profile, InviteMemberData::fromInput([
        'email' => $recipient->email,
        'role' => MemberRole::Editor->value,
    ]));
    $token = (string) $invite->getAttribute('token');

    $this->actingAs($stranger)->get(route('invitations.show', ['token' => $token]))->assertNotFound();
    $this->postJson(route('invitations.accept', ['token' => $token]))->assertUnprocessable();
    $this->actingAs($recipient)->get(route('invitations.show', ['token' => $token]))
        ->assertOk()
        ->assertSee(__('app.invitation_accept'))
        ->assertSee(__('app.invitation_role', ['role' => __('app.member_roles.editor')]))
        ->assertHeader('Referrer-Policy', 'no-referrer');

    expect($invite->fresh()->accepted_at)->toBeNull()
        ->and($profile->members()->where('user_id', $recipient->getKey())->exists())->toBeFalse();

    $this->post(route('invitations.accept', ['token' => $token]))
        ->assertRedirect(route('promises.index', ['profile' => $profile]));

    expect($invite->fresh()->accepted_at)->not->toBeNull()
        ->and($profile->members()->where('user_id', $recipient->getKey())->count())->toBe(1);
    $this->get(route('invitations.show', ['token' => $token]))->assertNotFound();
    $this->postJson(route('invitations.accept', ['token' => $token]))->assertUnprocessable();
});

test('deleting an account revokes old pending invitations addressed to it', function () {
    $owner = User::factory()->create();
    $recipient = User::factory()->create();
    $email = $recipient->email;
    $profile = $owner->financialProfiles()->firstOrFail();
    $invite = app(InviteMember::class)->handle($owner, $profile, InviteMemberData::fromInput([
        'email' => $email,
        'role' => MemberRole::Viewer->value,
    ]));
    $token = (string) $invite->getAttribute('token');

    Livewire::actingAs($recipient)->test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasNoErrors();

    expect($recipient->fresh())->toBeNull()
        ->and($invite->fresh()->revoked_at)->not->toBeNull();

    $replacement = User::factory()->create(['email' => $email]);
    $this->actingAs($replacement)->get(route('invitations.show', ['token' => $token]))->assertNotFound();
    $this->postJson(route('invitations.accept', ['token' => $token]))->assertUnprocessable();
});

test('owners can cancel only their own pending invitations and tokens cannot be reused', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $recipient = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $otherProfile = $other->financialProfiles()->firstOrFail();
    $data = InviteMemberData::fromInput(['email' => $recipient->email, 'role' => MemberRole::Viewer->value]);
    $invite = app(InviteMember::class)->handle($owner, $profile, $data);
    $foreign = app(InviteMember::class)->handle($other, $otherProfile, $data);
    $token = (string) $invite->getAttribute('token');

    Livewire::actingAs($owner)->test(Index::class, ['profile' => $profile])
        ->call('cancelInvitation', $foreign->getKey())->assertNotFound();
    Livewire::actingAs($owner)->test(Index::class, ['profile' => $profile])
        ->assertSee($recipient->email)
        ->call('cancelInvitation', $invite->getKey())->assertHasNoErrors()
        ->assertSee(__('app.invitation_pending_empty'));

    expect($invite->fresh()->revoked_at)->not->toBeNull()
        ->and($foreign->fresh()->revoked_at)->toBeNull();

    $this->actingAs($recipient)->get(route('invitations.show', ['token' => $token]))->assertNotFound();
    $this->postJson(route('invitations.accept', ['token' => $token]))->assertUnprocessable();
});
