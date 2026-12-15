<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Queries\PartyExposure;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\ObligationShare;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyPrivateNote;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

test('relationship statement distinguishes active balances from complete visible record history', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $membership = ProfileMember::query()->forceCreate(['profile_id' => $profile->getKey(), 'user_id' => $viewer->getKey(), 'role' => MemberRole::Viewer, 'accepted_at' => now()]);
    $make = fn (string $title, RecordVisibility $visibility, string $amount) => app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Statement person',
        'purpose' => $title,
        'direction' => Direction::Payable->value,
        'visibility' => $visibility->value,
        'amount' => $amount,
    ], 'MYR'));
    $active = $make('=1+1', RecordVisibility::Shared, '12.34');
    $other = $make('Other active statement record', RecordVisibility::Shared, '10.00');
    $archived = $make('Archived statement record', RecordVisibility::Shared, '50.00');
    $archived->forceFill(['is_archived' => true])->save();
    $make('Private statement secret', RecordVisibility::Private, '99.00');
    $party = $active->partyLinks()->firstOrFail()->party;
    $exposure = app(PartyExposure::class);
    expect($exposure->forParty($party, $viewer, [(string) $active->getKey()])['to_pay'])->toBe(['MYR' => 1234])
        ->and($exposure->forParty($party, $viewer, [])['to_pay'])->toBe([])
        ->and($exposure->forParty($party, $viewer, [(string) $other->getKey()])['to_pay'])->toBe(['MYR' => 1000]);
    $movement = MoneyMovement::factory()->for($active->obligations()->firstOrFail())->create([
        'entry' => MoneyEntry::Payment,
        'status' => MovementStatus::Voided,
        'void_reason' => 'Corrected',
        'recorded_by' => $owner->getKey(),
    ]);
    PartyPrivateNote::factory()->create(['party_id' => $party->getKey(), 'user_id' => $viewer->getKey(), 'note' => 'Viewer personal note']);
    $url = route('people.statement', [$profile, $party]);

    $response = $this->actingAs($viewer)->get($url)->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $csv = $response->streamedContent();
    expect($csv)->toContain('current_balance,,,,to_pay,,,MYR,2234')
        ->toContain("'=1+1")
        ->toContain('Archived statement record')
        ->toContain($movement->getKey())
        ->toContain('voided')
        ->toContain('whole_obligation')
        ->not->toContain('Private statement secret')
        ->not->toContain('Viewer personal note');

    $otherProfile = $viewer->financialProfiles()->firstOrFail();
    $this->get(route('people.statement', [$otherProfile, $party]))->assertNotFound();
    $membership->forceFill(['revoked_at' => now()])->save();
    $this->get($url)->assertNotFound();
});

test('relationship statement denies another account private party', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate(['profile_id' => $profile->getKey(), 'user_id' => $member->getKey(), 'role' => MemberRole::Viewer, 'accepted_at' => now()]);
    $party = Party::factory()->create(['profile_id' => $profile->getKey(), 'private_owner_id' => $owner->getKey()]);

    $this->actingAs($member)->get(route('people.statement', [$profile, $party]))->assertNotFound();
    $this->get(route('people.show', [$profile, $party]))->assertNotFound();
    $this->get(route('people.show', [$profile, '00000000-0000-0000-0000-000000000000']))->assertNotFound();
});

test('relationship exposure excludes another author’s private party even if a shared record references it', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate(['profile_id' => $profile->getKey(), 'user_id' => $member->getKey(), 'role' => MemberRole::Viewer, 'accepted_at' => now()]);
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Shared counterparty',
        'direction' => Direction::Payable->value,
        'visibility' => RecordVisibility::Shared->value,
        'amount' => '12.34',
    ], 'MYR'));
    $publicParty = $record->counterparties()->firstOrFail();
    $privateParty = Party::factory()->create(['profile_id' => $profile->getKey(), 'private_owner_id' => $owner->getKey()]);
    $link = $record->partyLinks()->firstOrFail();
    $link->forceFill(['party_id' => $privateParty->getKey()])->save();
    $exposure = app(PartyExposure::class)->forParties(collect([$publicParty, $privateParty]), $member);
    expect($exposure[$privateParty->getKey()]['to_pay'])->toBe([])
        ->and($exposure[$privateParty->getKey()]['open_count'])->toBe(0)
        ->and(app(PartyExposure::class)->forParty($privateParty, $owner)['to_pay'])->toBe(['MYR' => 1234]);
});

test('split exposure preserves share allocation without disclosing a hidden party', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate(['profile_id' => $profile->getKey(), 'user_id' => $member->getKey(), 'role' => MemberRole::Viewer, 'accepted_at' => now()]);
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Shared split',
        'direction' => Direction::Payable->value,
        'visibility' => RecordVisibility::Shared->value,
        'amount' => '12.34',
    ], 'MYR'));
    $publicParty = $record->counterparties()->firstOrFail();
    $privateParty = Party::factory()->create(['profile_id' => $profile->getKey(), 'private_owner_id' => $owner->getKey()]);
    $obligation = $record->obligations()->firstOrFail();
    foreach ([$publicParty, $privateParty] as $party) {
        ObligationShare::factory()->for($obligation)->create(['party_id' => $party->getKey(), 'share_bps' => 5000, 'baseline_minor' => 617]);
    }
    $exposure = app(PartyExposure::class)->forParties(collect([$publicParty, $privateParty]), $member);
    expect($exposure[$publicParty->getKey()]['to_pay'])->toBe(['MYR' => 617])
        ->and($exposure[$privateParty->getKey()]['to_pay'])->toBe([])
        ->and($exposure[$privateParty->getKey()]['open_count'])->toBe(0);
});
