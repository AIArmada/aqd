<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\LinkShareAccountData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\LinkShareAccount;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Show;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordParty;
use App\Features\PromiseTracker\Models\RecordShareAccountLink;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

/** @return array{0: User, 1: Record, 2: Party, 3: Party} */
function spSetup(bool $secondHasEmail = true): array
{
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'SpPrimary',
        'direction' => 'payable',
        'amount' => '120.00',
        'visibility' => 'shared',
    ], 'MYR'));
    $primary = $record->counterparties()->firstOrFail();
    PartyContact::query()->create([
        'party_id' => $primary->getKey(),
        'label' => 'email',
        'value' => 'primary@example.test',
        'is_primary' => true,
        'created_by' => $owner->getKey(),
    ]);

    $second = $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => 'SpSecond',
        'status' => PartyStatus::Active,
    ]);
    RecordParty::query()->create([
        'record_id' => $record->getKey(),
        'party_id' => $second->getKey(),
        'role' => PartyRole::Counterparty,
        'is_primary' => false,
    ]);
    if ($secondHasEmail) {
        PartyContact::query()->create([
            'party_id' => $second->getKey(),
            'label' => 'email',
            'value' => 'second@example.test',
            'is_primary' => true,
            'created_by' => $owner->getKey(),
        ]);
    }

    return [$owner, $record, $primary, $second];
}

test('owner picker preselects the sole primary but honors an explicit different recipient', function () {
    [$owner, $record, $primary, $second] = spSetup();

    $component = Livewire::actingAs($owner)->test(Show::class, ['profile' => $record->profile, 'record' => $record])
        ->assertSet('shareRecipientPartyId', (string) $primary->getKey())
        ->set('shareRecipientPartyId', (string) $second->getKey())
        ->call('createShare')
        ->assertHasNoErrors();

    $share = $record->shares()->latest('id')->firstOrFail();
    expect($share->recipient_party_id)->toBe((string) $second->getKey())
        ->and($share->recipient_email_snapshot)->toBe('second@example.test');
});

test('owner picker rejects a recipient who is not a counterparty on this promise', function () {
    [$owner, $record] = spSetup();
    $outsider = $record->profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => 'SpOutsider',
        'status' => PartyStatus::Active,
    ]);

    Livewire::actingAs($owner)->test(Show::class, ['profile' => $record->profile, 'record' => $record])
        ->set('shareRecipientPartyId', (string) $outsider->getKey())
        ->call('createShare')
        ->assertHasErrors(['recipientPartyId']);

    expect($record->shares()->count())->toBe(0);
});

test('picker shows when recipient verification is unavailable and snapshot stays immutable', function () {
    [$owner, $record, , $second] = spSetup(secondHasEmail: false);

    Livewire::actingAs($owner)->test(Show::class, ['profile' => $record->profile, 'record' => $record])
        ->assertSee(__('promises.share_verification_unavailable'))
        ->set('shareRecipientPartyId', (string) $second->getKey())
        ->call('createShare')
        ->assertHasNoErrors();

    $share = $record->shares()->latest('id')->firstOrFail();
    expect($share->recipient_email_snapshot)->toBeNull();

    // Adding an email later does not rewrite the snapshot taken at creation.
    PartyContact::query()->create([
        'party_id' => $second->getKey(),
        'label' => 'email',
        'value' => 'late@example.test',
        'is_primary' => true,
        'created_by' => $owner->getKey(),
    ]);
    expect($share->fresh()->recipient_email_snapshot)->toBeNull();
});

test('viewer members neither see the share panel nor can create shares', function () {
    [$owner, $record] = spSetup();
    $viewer = User::factory()->create();
    ProfileMember::query()->forceCreate([
        'profile_id' => $record->profile_id,
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);

    Livewire::actingAs($viewer)->test(Show::class, ['profile' => $record->profile, 'record' => $record])
        ->assertDontSee(__('promises.share_recipient_label'))
        ->assertDontSee(__('promises.create_share_link'))
        ->call('createShare')
        ->assertForbidden();

    expect($record->shares()->count())->toBe(0);
});

test('owner sees linked account grants and can revoke them', function () {
    [$owner, $record, , $second] = spSetup();
    $guest = User::factory()->create(['email' => 'second@example.test']);

    $component = Livewire::actingAs($owner)->test(Show::class, ['profile' => $record->profile, 'record' => $record])
        ->set('shareRecipientPartyId', (string) $second->getKey())
        ->call('createShare')
        ->assertHasNoErrors();
    $share = $record->shares()->latest('id')->firstOrFail();

    app(LinkShareAccount::class)->handle($guest, $share, LinkShareAccountData::fromInput(['consent' => '1']));
    $link = RecordShareAccountLink::query()->sole();

    $component->call('$refresh')
        ->assertSee(__('promises.share_history.linked_account', ['date' => $link->consented_at->format('d M Y')]));

    $component->call('revokeShareAccountLink', (string) $link->getKey())
        ->assertHasNoErrors()
        ->assertDontSee(__('promises.share_history.linked_account', ['date' => $link->consented_at->format('d M Y')]));

    expect($link->fresh()->revoked_at)->not->toBeNull();
});
