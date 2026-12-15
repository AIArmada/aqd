<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Obligations\SetObligationShares;
use App\Features\PromiseTracker\Actions\Parties\AddPartyContact;
use App\Features\PromiseTracker\Actions\Parties\AddPartyRelationship;
use App\Features\PromiseTracker\Actions\Parties\AddPaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\ArchiveParty;
use App\Features\PromiseTracker\Actions\Parties\AttestPaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\Data\PartyContactData;
use App\Features\PromiseTracker\Actions\Parties\Data\PartyRelationshipData;
use App\Features\PromiseTracker\Actions\Parties\Data\PaymentDestinationData;
use App\Features\PromiseTracker\Actions\Parties\RemovePartyContact;
use App\Features\PromiseTracker\Actions\Parties\RemovePartyRelationship;
use App\Features\PromiseTracker\Actions\Parties\RemovePaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\RestoreParty;
use App\Features\PromiseTracker\Actions\Parties\RevealPaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\SetPrimaryContact;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyRelationshipKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\PaymentDestinationKind;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\PartyRecordHistory;
use App\Features\PromiseTracker\EntryPoints\Livewire\Parties\Index;
use App\Features\PromiseTracker\EntryPoints\Livewire\Parties\Show;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationShare;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\QuantitySubject;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordParty;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('contacts support add remove primary changes and database uniqueness', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $party = $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => 'Ali',
        'status' => PartyStatus::Active,
    ]);

    $first = app(AddPartyContact::class)->handle($owner, $party, PartyContactData::fromInput([
        'label' => 'mobile',
        'value' => '+60123456789',
        'isPrimary' => true,
    ]));
    $second = app(AddPartyContact::class)->handle($owner, $party, PartyContactData::fromInput([
        'label' => 'WhatsApp',
        'value' => '@ali',
        'isPrimary' => false,
    ]));
    app(SetPrimaryContact::class)->handle($owner, $second);

    expect($first->fresh()->is_primary)->toBeFalse()
        ->and($second->fresh()->is_primary)->toBeTrue();

    app(RemovePartyContact::class)->handle($owner, $first);
    $this->assertDatabaseMissing('party_contacts', ['id' => $first->getKey()]);
    app(RemovePartyContact::class)->handle($owner, $second);
});

test('party contact primary uniqueness is enforced by the database index', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $party = $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => 'Ali',
        'status' => PartyStatus::Active,
    ]);

    PartyContact::factory()->for($party)->create(['is_primary' => true]);

    expect(fn () => PartyContact::factory()->for($party)->create(['is_primary' => true]))
        ->toThrow(QueryException::class);
});

test('contact writes are viewer-blocked and party routes stay profile scoped', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $otherOwner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $otherProfile = $otherOwner->financialProfiles()->firstOrFail();
    $party = $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => 'Ali',
        'status' => PartyStatus::Active,
    ]);
    $otherParty = $otherProfile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => 'Other Ali',
        'status' => PartyStatus::Active,
    ]);
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);

    expect(fn () => app(AddPartyContact::class)->handle($viewer, $party, PartyContactData::fromInput([
        'label' => 'email',
        'value' => 'ali@example.test',
    ])))->toThrow(AuthorizationException::class);

    $this->actingAs($owner)
        ->get(route('people.show', [$otherProfile, $otherParty]))
        ->assertNotFound();
});

test('payment destinations are encrypted masked by default audited on reveal and independent of movements', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $party = $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => 'Ahmad',
        'status' => PartyStatus::Active,
    ]);
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $destination = app(AddPaymentDestination::class)->handle($owner, $party, PaymentDestinationData::fromInput([
        'kind' => PaymentDestinationKind::BankAccount->value,
        'label' => 'Main account',
        'details' => '1234567894567',
    ]));
    $ciphertext = (string) DB::table('payment_destinations')->where('id', $destination->getKey())->value('details_encrypted');

    expect($ciphertext)->not->toContain('1234567894567')
        ->and($destination->fresh()->details_encrypted)->toBe('1234567894567');
    $this->actingAs($owner)->get(route('people.show', [$profile, $party]))
        ->assertOk()->assertSee('•••• 4567')->assertDontSee('1234567894567')->assertSee('Reveal once');

    expect(app(RevealPaymentDestination::class)->handle($owner, $destination))->toBe('1234567894567');
    $this->assertDatabaseHas('activity_entries', [
        'subject_id' => $destination->getKey(),
        'action' => 'payment_destination_revealed',
        'actor_user_id' => $owner->getKey(),
    ]);

    $attested = app(AttestPaymentDestination::class)->handle($owner, $destination);
    expect($attested->isAttested())->toBeTrue()
        ->and($attested->attested_by)->toBe($owner->getKey())
        ->and($attested->attested_at)->not->toBeNull()
        ->and($attested->toArray())->not->toHaveKey('is_verified');

    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => $party->display_name,
        'partyId' => $party->getKey(),
        'visibility' => 'shared',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $before = $destination->fresh()->getAttributes();
    app(RecordMoneyMovement::class)->handle($owner, $record->obligations->firstOrFail(), RecordMovementData::settlement(1000, 'MYR', today()->toDateString()));
    expect($destination->fresh()->getAttributes())->toMatchArray([
        'id' => $before['id'],
        'label' => $before['label'],
        'attested_by' => $before['attested_by'],
        'attested_at' => $before['attested_at'],
    ]);

    $removable = app(AddPaymentDestination::class)->handle($owner, $party, PaymentDestinationData::fromInput([
        'kind' => PaymentDestinationKind::Other->value,
        'label' => 'Temporary reference',
        'details' => 'Remove me',
    ]));
    app(RemovePaymentDestination::class)->handle($owner, $removable);
    $this->assertDatabaseMissing('payment_destinations', ['id' => $removable->getKey()]);

    expect(fn () => app(RevealPaymentDestination::class)->handle($viewer, $destination))
        ->toThrow(AuthorizationException::class);
    $this->actingAs($viewer)
        ->get(route('people.show', [$profile, $party]))
        ->assertOk()
        ->assertSee('•••• 4567')
        ->assertDontSee('Reveal once')
        ->assertDontSee('1234567894567');
});

test('relationships stay directed, render from both sides, reject self and duplicates, and require one profile', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $otherOwner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $otherProfile = $otherOwner->financialProfiles()->firstOrFail();
    $ali = $profile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'Ali', 'status' => PartyStatus::Active]);
    $ahmad = $profile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'Ahmad', 'status' => PartyStatus::Active]);
    $otherParty = $otherProfile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'Other', 'status' => PartyStatus::Active]);
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);

    $data = PartyRelationshipData::fromInput([
        'toPartyId' => $ahmad->getKey(),
        'kind' => PartyRelationshipKind::AssistantOf->value,
    ]);
    $relationship = app(AddPartyRelationship::class)->handle($owner, $ali, $data);

    $this->actingAs($owner)->get(route('people.show', [$profile, $ali]))
        ->assertOk()->assertSee('Ali — assistant of → Ahmad')->assertSee('Assists');
    $this->actingAs($owner)->get(route('people.show', [$profile, $ahmad]))
        ->assertOk()->assertSee('Ali — assistant of → Ahmad')->assertSee('Assisted by');

    expect(fn () => app(AddPartyRelationship::class)->handle($owner, $ali, $data))
        ->toThrow(ValidationException::class);
    expect(fn () => app(AddPartyRelationship::class)->handle($owner, $ali, PartyRelationshipData::fromInput([
        'toPartyId' => $ali->getKey(),
        'kind' => PartyRelationshipKind::AssistantOf->value,
    ])))->toThrow(ValidationException::class);
    expect(fn () => app(AddPartyRelationship::class)->handle($owner, $ali, PartyRelationshipData::fromInput([
        'toPartyId' => $otherParty->getKey(),
        'kind' => PartyRelationshipKind::AssistantOf->value,
    ])))->toThrow(ValidationException::class);
    expect(fn () => app(AddPartyRelationship::class)->handle($viewer, $ali, PartyRelationshipData::fromInput([
        'toPartyId' => $ahmad->getKey(),
        'kind' => PartyRelationshipKind::RelativeOf->value,
    ])))->toThrow(AuthorizationException::class);

    app(RemovePartyRelationship::class)->handle($owner, $relationship);
    $this->assertDatabaseMissing('party_relationships', ['id' => $relationship->getKey()]);
});

test('people workspace supports read-only members and reauthorizes writes', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $profile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'Searchable Ali', 'status' => PartyStatus::Active]);
    $profile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'Unrelated Zain', 'status' => PartyStatus::Active]);

    $this->actingAs($viewer)->get(route('people.index', $profile))->assertOk()->assertSee('Searchable Ali')->assertDontSee(__('app.add_someone'));
    Livewire::test(Index::class, ['profile' => $profile])
        ->set('search', 'searchable')
        ->assertSee('Searchable Ali')
        ->assertDontSee('Unrelated Zain')
        ->set('name', 'Forbidden write')
        ->call('save')
        ->assertForbidden();

    $component = Livewire::test(Index::class, ['profile' => $profile]);
    $member->forceFill(['revoked_at' => now()])->save();
    $component->set('search', 'Ali')->assertForbidden();
});

test('people record search and archive filters preserve party and record visibility', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $membership = ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
    ]);
    $party = $profile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'Statement contact', 'status' => PartyStatus::Active]);
    $makeRecord = function (string $title, bool $archived, RecordVisibility $visibility) use ($profile, $owner, $party): void {
        $record = Record::factory()->create([
            'profile_id' => $profile->getKey(),
            'created_by' => $owner->getKey(),
            'title' => $title,
            'is_archived' => $archived,
            'visibility' => $visibility,
        ]);
        RecordParty::factory()->create(['record_id' => $record->getKey(), 'party_id' => $party->getKey()]);
    };
    $makeRecord('Repair invoice alpha', false, RecordVisibility::Shared);
    $makeRecord('Purchase invoice beta', false, RecordVisibility::Shared);
    $makeRecord('Archived invoice gamma', true, RecordVisibility::Shared);
    $makeRecord('Private invoice delta', true, RecordVisibility::Private);
    Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'title' => 'Unlinked invoice epsilon']);

    $this->actingAs($viewer);
    $component = Livewire::test(Show::class, ['profile' => $profile, 'party' => $party])
        ->assertSee('Repair invoice alpha')
        ->assertSee('Purchase invoice beta')
        ->assertDontSee('Archived invoice gamma')
        ->set('recordSearch', 'REPAIR')
        ->assertSee('Repair invoice alpha')
        ->assertDontSee('Purchase invoice beta')
        ->set('recordSearch', '%')
        ->assertSee(__('app.no_matching_records'))
        ->set('recordSearch', 'invoice')
        ->set('recordFilter', 'archived')
        ->assertSee('Archived invoice gamma')
        ->assertDontSee('Repair invoice alpha')
        ->assertDontSee('Private invoice delta')
        ->set('recordFilter', 'all')
        ->assertSee('Repair invoice alpha')
        ->assertSee('Archived invoice gamma')
        ->assertDontSee('Private invoice delta')
        ->assertDontSee('Unlinked invoice epsilon')
        ->set('recordFilter', 'invalid')
        ->assertSee('Repair invoice alpha')
        ->assertDontSee('Archived invoice gamma');

    $membership->forceFill(['revoked_at' => now()])->save();
    $component->set('recordSearch', 'alpha')->assertNotFound();
});

test('relationship history includes split records and archived movements without private disclosure', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
    ]);
    $party = $profile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'History contact', 'status' => PartyStatus::Active]);
    $split = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'title' => 'Split record reference', 'visibility' => RecordVisibility::Shared]);
    $money = Obligation::factory()->for($split)->create(['title' => 'Split obligation']);
    ObligationShare::factory()->create(['obligation_id' => $money->getKey(), 'party_id' => $party->getKey(), 'share_bps' => 10000]);
    $movement = MoneyMovement::factory()->for($money)->create(['entry' => MoneyEntry::Payment, 'occurred_on' => today()->subDays(2), 'recorded_by' => $owner->getKey(), 'amount_minor' => 1234]);
    $voided = MoneyMovement::factory()->for($money)->create(['entry' => MoneyEntry::Payment, 'status' => MovementStatus::Voided, 'void_reason' => 'Correction', 'occurred_on' => today()->subDay(), 'recorded_by' => $owner->getKey()]);
    $archived = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'title' => 'Archived return reference', 'is_archived' => true, 'visibility' => RecordVisibility::Shared]);
    RecordParty::factory()->create(['record_id' => $archived->getKey(), 'party_id' => $party->getKey()]);
    $quantity = Obligation::factory()->for($archived)->create(['subject_type' => SubjectType::Quantity, 'title' => 'Returned item']);
    QuantitySubject::factory()->create(['obligation_id' => $quantity->getKey(), 'unit' => 'book']);
    $return = QuantityReturn::factory()->for($quantity)->create(['occurred_on' => today(), 'recorded_by' => $owner->getKey()]);
    $private = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'title' => 'Hidden history reference', 'visibility' => RecordVisibility::Private]);
    RecordParty::factory()->create(['record_id' => $private->getKey(), 'party_id' => $party->getKey()]);
    $hidden = Obligation::factory()->for($private)->create();
    MoneyMovement::factory()->for($hidden)->create(['recorded_by' => $owner->getKey()]);

    $history = app(PartyRecordHistory::class)->forParty($party, $viewer);
    expect(array_map(static fn (MoneyMovement|QuantityReturn $entry): string => (string) $entry->getKey(), $history))
        ->toBe([$return->getKey(), $voided->getKey(), $movement->getKey()]);
    expect(app(PartyRecordHistory::class)->forParty($party, User::factory()->create()))->toBe([]);

    $this->actingAs($viewer)->get(route('people.show', [$profile, $party]))
        ->assertOk()
        ->assertSee('Split record reference')
        ->assertSee('Archived return reference')
        ->assertSee(__('app.party_history_statuses.voided'))
        ->assertDontSee('Hidden history reference');
});

test('a split participant with an open obligation cannot be archived or assigned while archived', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $party = $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => 'Split participant',
        'status' => PartyStatus::Active,
    ]);
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Principal counterparty',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'visibility' => RecordVisibility::Shared->value,
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $shares = SetObligationSharesData::fromInput(['shares' => [['partyId' => $party->getKey(), 'shareBps' => 10000]]]);

    app(ArchiveParty::class)->handle($owner, $party);
    expect(fn () => app(SetObligationShares::class)->handle($owner, $obligation, $shares))->toThrow(ValidationException::class)
        ->and($obligation->shares()->count())->toBe(0);

    app(RestoreParty::class)->handle($owner, $party);
    app(SetObligationShares::class)->handle($owner, $obligation, $shares);
    expect(fn () => app(ArchiveParty::class)->handle($owner, $party))->toThrow(ValidationException::class)
        ->and($party->refresh()->status)->toBe(PartyStatus::Active)
        ->and($obligation->shares()->count())->toBe(1);

    app(SetObligationShares::class)->handle($owner, $obligation, SetObligationSharesData::fromInput(['shares' => []]));
    expect(app(ArchiveParty::class)->handle($owner, $party)->status)->toBe(PartyStatus::Archived);
});
