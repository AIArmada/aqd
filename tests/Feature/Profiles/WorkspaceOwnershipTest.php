<?php

use App\Features\PromiseTracker\Actions\Data\ChangeMemberRoleData;
use App\Features\PromiseTracker\Actions\Data\CreateApiTokenData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\InviteMemberData;
use App\Features\PromiseTracker\Actions\Data\SetExchangeRateData;
use App\Features\PromiseTracker\Actions\Profiles\AcceptWorkspaceOwnership;
use App\Features\PromiseTracker\Actions\Profiles\ChangeMemberRole;
use App\Features\PromiseTracker\Actions\Profiles\CreateApiToken;
use App\Features\PromiseTracker\Actions\Profiles\InviteMember;
use App\Features\PromiseTracker\Actions\Profiles\OfferWorkspaceOwnership;
use App\Features\PromiseTracker\Actions\Profiles\RecoverPrivateWorkspace;
use App\Features\PromiseTracker\Actions\Profiles\RevokeApiToken;
use App\Features\PromiseTracker\Actions\Profiles\SetExchangeRate;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\EntryPoints\Livewire\Members\Index;
use App\Features\PromiseTracker\EntryPoints\Livewire\Profiles\Memberships;
use App\Features\PromiseTracker\EntryPoints\Livewire\Profiles\Tokens;
use App\Features\PromiseTracker\Models\ApiToken;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\ProfileOwnershipOffer;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('two password-confirmed members transfer ownership without transferring private records or old credentials', function () {
    $owner = User::factory()->create();
    $recipient = User::factory()->create();
    $stranger = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $oldMember = $profile->members()->where('user_id', $owner->getKey())->firstOrFail();
    $member = ProfileMember::factory()->create([
        'profile_id' => $profile->getKey(),
        'user_id' => $recipient->getKey(),
        'role' => MemberRole::Editor,
    ]);
    $make = fn (string $name, RecordVisibility $visibility) => app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => $name,
        'direction' => Direction::Payable->value,
        'amount' => '12.34',
        'visibility' => $visibility->value,
    ], 'MYR'));
    $private = $make('Former owner private', RecordVisibility::Private);
    $shared = $make('Shared ledger', RecordVisibility::Shared);
    $share = app(CreateRecordShare::class)->handle($owner, $shared, CreateRecordShareData::fromInput(['recipientPartyId' => $shared->counterparties()->firstOrFail()->getKey()]));
    $oldToken = ApiToken::factory()->create(['profile_id' => $profile->getKey(), 'user_id' => $owner->getKey()]);
    $newToken = ApiToken::factory()->create(['profile_id' => $profile->getKey(), 'user_id' => $recipient->getKey()]);
    $invite = app(InviteMember::class)->handle($owner, $profile, InviteMemberData::fromInput([
        'email' => $stranger->email,
        'role' => MemberRole::Viewer->value,
    ]));
    Livewire::actingAs($owner)->test(Index::class, ['profile' => $profile])
        ->set('ownershipRecipient', $member->getKey())
        ->set('ownershipPassword', 'wrong')
        ->call('offerOwnership')->assertHasErrors('ownershipPassword')->assertSet('ownershipPassword', '');
    expect(ProfileOwnershipOffer::query()->count())->toBe(0);

    Livewire::actingAs($owner)->test(Index::class, ['profile' => $profile])
        ->set('ownershipRecipient', $member->getKey())
        ->set('ownershipPassword', 'password')
        ->call('offerOwnership')->assertHasNoErrors();
    $offer = ProfileOwnershipOffer::query()->sole();
    expect($profile->fresh()->owner_user_id)->toBe($owner->getKey());
    Livewire::actingAs($stranger)->test(Memberships::class)
        ->set('password', 'password')
        ->call('acceptOwnership', $offer->getKey())->assertForbidden();
    Livewire::actingAs($recipient)->test(Memberships::class)
        ->set('password', 'wrong')
        ->call('acceptOwnership', $offer->getKey())->assertHasErrors('password')->assertSet('password', '');
    Livewire::actingAs($recipient)->test(Memberships::class)
        ->assertSee(__('app.ownership_accept_intro'))
        ->set('password', 'password')
        ->call('acceptOwnership', $offer->getKey())->assertRedirect(route('today.index', $profile));

    expect($profile->fresh()->owner_user_id)->toBe($recipient->getKey())
        ->and($oldMember->fresh()->revoked_at)->not->toBeNull()
        ->and($oldMember->fresh()->role)->toBe(MemberRole::Viewer)
        ->and($member->fresh()->role)->toBe(MemberRole::Owner)
        ->and($oldToken->fresh())->toBeNull()
        ->and($newToken->fresh())->toBeNull()
        ->and($invite->fresh()->revoked_at)->not->toBeNull()
        ->and($share['share']->fresh()->revoked_at)->not->toBeNull()
        ->and($offer->fresh())->toBeNull()
        ->and($owner->financialProfiles()->count())->toBe(1)
        ->and(app(ProfileAccess::class)->role($owner, $profile))->toBeNull()
        ->and(app(ProfileAccess::class)->role($recipient, $profile))->toBe(MemberRole::Owner);
    $this->actingAs($owner)->get(route('promises.show', [$profile, $shared]))->assertNotFound();
    $this->actingAs($recipient)->get(route('promises.show', [$profile, $shared]))->assertOk();
    $this->get(route('promises.show', [$profile, $private]))->assertNotFound();
    $destination = app(RecoverPrivateWorkspace::class)->handle($owner, $oldMember->getKey());
    expect($private->fresh()->profile_id)->toBe($destination->getKey())
        ->and($private->fresh()->created_by)->toBe($owner->getKey())
        ->and($shared->fresh()->profile_id)->toBe($profile->getKey());
});

test('role changes invalidate ownership offers and expired offers cannot be accepted', function () {
    $owner = User::factory()->create();
    $recipient = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::factory()->create(['profile_id' => $profile->getKey(), 'user_id' => $recipient->getKey(), 'role' => MemberRole::Editor]);
    $offer = app(OfferWorkspaceOwnership::class)->handle($owner, $profile, $member->getKey());
    $member = app(ChangeMemberRole::class)->handle($owner, $member, ChangeMemberRoleData::fromInput(['role' => MemberRole::Viewer->value]));
    expect($offer->fresh())->toBeNull();
    $offer = app(OfferWorkspaceOwnership::class)->handle($owner, $profile, $member->getKey());
    $this->travel(8)->days();
    expect(fn () => app(AcceptWorkspaceOwnership::class)->handle($recipient, $offer->getKey()))->toThrow(ValidationException::class);
    expect($profile->fresh()->owner_user_id)->toBe($owner->getKey());
});

test('former owner cannot manage tokens or exchange rates from stale models or hydrated screens', function () {
    $owner = User::factory()->create();
    $recipient = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::factory()->create(['profile_id' => $profile->getKey(), 'user_id' => $recipient->getKey(), 'role' => MemberRole::Editor]);
    $screen = Livewire::actingAs($owner)->test(Tokens::class, ['profile' => $profile]);
    $offer = app(OfferWorkspaceOwnership::class)->handle($owner, $profile, $member->getKey());
    app(AcceptWorkspaceOwnership::class)->handle($recipient, $offer->getKey());
    $newToken = app(CreateApiToken::class)->handle($recipient, $profile, CreateApiTokenData::fromInput(['name' => 'New owner only']));
    expect(fn () => app(CreateApiToken::class)->handle($owner, $profile, CreateApiTokenData::fromInput(['name' => 'Stale owner'])))->toThrow(AuthorizationException::class);
    expect(fn () => app(RevokeApiToken::class)->handle($owner, $profile, $newToken))->toThrow(AuthorizationException::class);
    expect(fn () => app(SetExchangeRate::class)->handle($owner, $profile, SetExchangeRateData::fromInput([
        'from' => 'MYR', 'to' => 'USD', 'rate' => '0.25', 'ratedOn' => today()->toDateString(), 'source' => 'Manual',
    ])))->toThrow(AuthorizationException::class);

    $screen->call('$refresh')->assertForbidden();
    expect($newToken->fresh())->not->toBeNull()
        ->and($profile->exchangeRates()->count())->toBe(0);
});

test('unsuccessful workspace leave and ownership cancellation clear submitted credentials', function () {
    $owner = User::factory()->create();
    $recipient = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::factory()->create(['profile_id' => $profile->getKey(), 'user_id' => $recipient->getKey(), 'role' => MemberRole::Editor]);
    $offer = app(OfferWorkspaceOwnership::class)->handle($owner, $profile, $member->getKey());

    Livewire::actingAs($recipient)->test(Memberships::class)
        ->set('password', 'wrong')
        ->call('leave', $member->getKey())->assertHasErrors('password')->assertSet('password', '')
        ->set('password', 'wrong')
        ->call('declineOwnership', $offer->getKey())->assertHasErrors('password')->assertSet('password', '');
    Livewire::actingAs($owner)->test(Index::class, ['profile' => $profile])
        ->set('ownershipPassword', 'wrong')
        ->call('cancelOwnership', $offer->getKey())->assertHasErrors('ownershipPassword')->assertSet('ownershipPassword', '');

    expect($member->fresh()->revoked_at)->toBeNull()
        ->and($offer->fresh())->not->toBeNull();
});
