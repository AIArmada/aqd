<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\SetRecordVisibilityData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Records\SetRecordVisibility;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Queries\PartySearch;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

test('private counterparties are not discoverable or reusable in another namespace', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
    ]);
    $input = [
        'partyName' => 'Confidential counterparty',
        'direction' => Direction::Payable->value,
        'amount' => '20.00',
    ];
    $private = app(CreatePromise::class)->handle($editor, $profile, CreatePromiseData::fromInput($input, 'MYR'));
    $privateParty = $private->counterparties()->firstOrFail();

    expect($private->visibility)->toBe(RecordVisibility::Private)
        ->and($privateParty->private_owner_id)->toBe($editor->getKey())
        ->and(app(PartySearch::class)->forProfile($profile, 'Confidential', $owner->getKey())->isEmpty())->toBeTrue()
        ->and(app(PartySearch::class)->forProfile($profile, 'Confidential', null)->isEmpty())->toBeTrue();

    expect(fn () => app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput($input + [
        'partyId' => $privateParty->getKey(),
    ], 'MYR')))->toThrow(ValidationException::class);
    expect(fn () => app(CreatePromise::class)->handle($editor, $profile, CreatePromiseData::fromInput(array_replace($input, [
        'partyId' => $privateParty->getKey(),
        'visibility' => RecordVisibility::Shared->value,
    ]), 'MYR')))->toThrow(ValidationException::class);

    $shared = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput(array_replace($input, [
        'visibility' => RecordVisibility::Shared->value,
    ]), 'MYR'));
    $sharedParty = $shared->counterparties()->firstOrFail();
    expect($sharedParty->getKey())->not->toBe($privateParty->getKey())
        ->and($sharedParty->private_owner_id)->toBeNull();

    $this->actingAs($owner)->get(route('people.show', [$profile, $privateParty]))->assertNotFound();
    $this->get(route('people.show', [$profile, $sharedParty]))->assertOk();
    $this->actingAs($editor)->get(route('people.show', [$profile, $privateParty]))->assertOk();
});

test('publishing a record moves only its participant links, not private contact details', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Private identity',
        'direction' => Direction::Payable->value,
        'amount' => '25.00',
        'visibility' => RecordVisibility::Private->value,
    ], 'MYR'));
    $privateParty = $record->counterparties()->firstOrFail();
    PartyContact::factory()->create([
        'party_id' => $privateParty->getKey(),
        'label' => 'email',
        'value' => 'confidential@example.test',
        'created_by' => $user->getKey(),
    ]);
    $initialShare = app(CreateRecordShare::class)->handle($user, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $published = app(SetRecordVisibility::class)->handle($user, $record, SetRecordVisibilityData::fromInput([
        'visibility' => RecordVisibility::Shared->value,
    ]));
    $sharedParty = $published->counterparties()->firstOrFail();

    expect($sharedParty->getKey())->not->toBe($privateParty->getKey())
        ->and($sharedParty->private_owner_id)->toBeNull()
        ->and($sharedParty->contacts()->count())->toBe(0)
        ->and($privateParty->fresh()->private_owner_id)->toBe($user->getKey())
        ->and($privateParty->contacts()->count())->toBe(1);

    expect($initialShare['share']->fresh()->revoked_at)->not->toBeNull();
    $this->get(route('shares.show', ['token' => $initialShare['token']]))->assertNotFound();
    $sharedLink = app(CreateRecordShare::class)->handle($user, $published, CreateRecordShareData::fromInput(['recipientPartyId' => $sharedParty->getKey()]));
    $privateAgain = app(SetRecordVisibility::class)->handle($user, $published, SetRecordVisibilityData::fromInput([
        'visibility' => RecordVisibility::Private->value,
    ]));
    expect($privateAgain->counterparties()->firstOrFail()->getKey())->toBe($privateParty->getKey())
        ->and($sharedLink['share']->fresh()->revoked_at)->not->toBeNull();
    $this->get(route('shares.show', ['token' => $sharedLink['token']]))->assertNotFound();
});
