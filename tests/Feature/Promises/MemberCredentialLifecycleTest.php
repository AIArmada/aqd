<?php

use App\Features\PromiseTracker\Actions\Data\ChangeMemberRoleData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\InviteMemberData;
use App\Features\PromiseTracker\Actions\Profiles\AcceptInvitation;
use App\Features\PromiseTracker\Actions\Profiles\ChangeMemberRole;
use App\Features\PromiseTracker\Actions\Profiles\InviteMember;
use App\Features\PromiseTracker\Actions\Profiles\RecoverPrivateWorkspace;
use App\Features\PromiseTracker\Actions\Profiles\RemoveMember;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\EntryPoints\Livewire\Profiles\Memberships;
use App\Features\PromiseTracker\Models\ApiToken;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('membership changes permanently revoke issued shares and outstanding invitations without publishing private records', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $invite = fn () => app(InviteMember::class)->handle($owner, $profile, InviteMemberData::fromInput([
        'email' => $editor->email,
        'role' => MemberRole::Editor->value,
    ]));
    $initial = $invite();
    $member = app(AcceptInvitation::class)->handle($editor, (string) $initial->getAttribute('token'));
    $pending = $invite();
    expect(fn () => app(AcceptInvitation::class)->handle($editor, (string) $pending->getAttribute('token')))->toThrow(ValidationException::class);

    $record = app(CreatePromise::class)->handle($editor, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Private counterparty',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'visibility' => RecordVisibility::Private->value,
    ], 'MYR'));
    $share = app(CreateRecordShare::class)->handle($editor, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $token = ApiToken::factory()->create([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
    ]);
    $url = route('shares.show', ['token' => $share['token']]);
    $this->get($url)->assertOk();

    $member = app(ChangeMemberRole::class)->handle($owner, $member, ChangeMemberRoleData::fromInput(['role' => MemberRole::Viewer->value]));
    expect($share['share']->fresh()->revoked_at)->not->toBeNull()
        ->and($pending->fresh()->revoked_at)->not->toBeNull()
        ->and($token->fresh())->toBeNull();
    $this->get($url)->assertNotFound();
    $member = app(ChangeMemberRole::class)->handle($owner, $member, ChangeMemberRoleData::fromInput(['role' => MemberRole::Editor->value]));
    $this->get($url)->assertNotFound();

    $newShare = app(CreateRecordShare::class)->handle($editor, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $staleInvite = $invite();
    app(RemoveMember::class)->handle($owner, $member);
    expect($newShare['share']->fresh()->revoked_at)->not->toBeNull()
        ->and($staleInvite->fresh()->revoked_at)->not->toBeNull()
        ->and($record->fresh()->visibility)->toBe(RecordVisibility::Private)
        ->and($record->fresh()->created_by)->toBe($editor->getKey());
    $newUrl = route('shares.show', ['token' => $newShare['token']]);
    $this->get($newUrl)->assertNotFound();
    expect(fn () => app(AcceptInvitation::class)->handle($editor, (string) $staleInvite->getAttribute('token')))->toThrow(ValidationException::class);

    $freshInvite = $invite();
    app(AcceptInvitation::class)->handle($editor, (string) $freshInvite->getAttribute('token'));
    $this->get($url)->assertNotFound();
    $this->get($newUrl)->assertNotFound();
    $this->actingAs($owner)->get(route('promises.show', [$profile, $record]))->assertNotFound();
    $this->actingAs($editor)->get(route('promises.show', [$profile, $record]))->assertOk();
});

test('a member can leave voluntarily and recover private records without an owner action', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $stranger = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::factory()->create([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
    ]);
    $record = app(CreatePromise::class)->handle($editor, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Recoverable person',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'visibility' => RecordVisibility::Private->value,
    ], 'MYR'));
    $token = ApiToken::factory()->create(['profile_id' => $profile->getKey(), 'user_id' => $editor->getKey()]);

    expect(fn () => app(RemoveMember::class)->handle($stranger, $member))->toThrow(AuthorizationException::class);
    Livewire::actingAs($stranger)->test(Memberships::class)
        ->set('password', 'password')
        ->call('leave', $member->getKey())
        ->assertNotFound();
    Livewire::actingAs($editor)->test(Memberships::class)
        ->set('password', 'wrong')
        ->call('leave', $member->getKey())
        ->assertHasErrors('password');

    expect($member->fresh()->revoked_at)->toBeNull();

    Livewire::actingAs($editor)->test(Memberships::class)
        ->set('password', 'password')
        ->call('leave', $member->getKey())
        ->assertHasNoErrors()
        ->assertSee(__('app.workspace_leave_complete'));

    expect($member->fresh()->revoked_at)->not->toBeNull()
        ->and($token->fresh())->toBeNull()
        ->and($record->fresh()->profile_id)->toBe($profile->getKey());
    $this->actingAs($editor)->get(route('promises.show', [$profile, $record]))->assertNotFound();

    $destination = app(RecoverPrivateWorkspace::class)->handle($editor, $member->getKey());

    expect($record->fresh()->profile_id)->toBe($destination->getKey())
        ->and($record->fresh()->created_by)->toBe($editor->getKey())
        ->and($record->fresh()->visibility)->toBe(RecordVisibility::Private);
    $this->actingAs($owner)->get(route('promises.show', [$destination, $record]))->assertNotFound();
});

test('owners cannot leave their own workspace', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = $profile->members()->where('user_id', $owner->getKey())->firstOrFail();

    expect(fn () => app(RemoveMember::class)->handle($owner, $member))->toThrow(ValidationException::class);

    Livewire::actingAs($owner)->test(Memberships::class)
        ->set('password', 'password')
        ->call('leave', $member->getKey())
        ->assertNotFound();

    expect($member->fresh()->revoked_at)->toBeNull();
});
