<?php

use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Actions\Obligations\AddObligation;
use App\Features\PromiseTracker\Actions\Obligations\SetObligationShares;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Show;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('promise part selection scopes settlement and rejects another record obligation', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $make = fn (string $name) => app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $name,
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $record = $make('Multiple parts');
    $first = $record->obligations()->firstOrFail();
    $second = app(AddObligation::class)->handle($user, $record, AddObligationData::fromInput([
        'direction' => Direction::Receivable->value,
        'amount' => '50.00',
    ], 'MYR'));
    $outside = $make('Another record')->obligations()->firstOrFail();

    $component = Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->assertSet('selectedObligationId', $first->getKey())
        ->assertSee(__('promises.record_payment'))
        ->set('partialAmount', '20.00')
        ->call('selectObligation', $second->getKey())
        ->assertSet('selectedObligationId', $second->getKey())
        ->assertSee(__('promises.record_collection'))
        ->assertSet('partialAmount', '')
        ->set('partialAmount', '10.00')
        ->call('recordPartial')
        ->assertHasNoErrors();

    expect($first->moneyMovements()->count())->toBe(1)
        ->and($second->moneyMovements()->where('entry', MoneyEntry::Collection->value)->count())->toBe(1);

    $component->call('selectObligation', $outside->getKey())->assertNotFound();
});

test('relationship shortcuts target the exact part and never grant viewer write access', function () {
    $user = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Shortcut person',
        'direction' => Direction::Payable->value,
        'visibility' => 'shared',
        'amount' => '100.00',
    ], 'MYR'));
    $second = app(AddObligation::class)->handle($user, $record, AddObligationData::fromInput([
        'direction' => Direction::Receivable->value,
        'amount' => '50.00',
    ], 'MYR'));
    $party = $record->partyLinks()->firstOrFail()->party;
    $url = route('promises.show', [$profile, $record, 'part' => $second->getKey()]);
    $this->actingAs($user)->get(route('people.show', [$profile, $party]))
        ->assertOk()->assertSee($url.'#promise-summary')->assertSee($url.'#promise-message');
    $this->get($url)->assertOk();
    Livewire::withQueryParams(['part' => $second->getKey()])->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->assertSet('selectedObligationId', $second->getKey());
    $this->get(route('promises.show', [$profile, $record, 'part' => 'malformed']))->assertNotFound();

    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
    ]);
    $this->actingAs($viewer)->get(route('people.show', [$profile, $party]))
        ->assertOk()->assertDontSee($url.'#promise-summary')->assertDontSee($url.'#promise-message');
});

test('copying a promise prefills the selected part without deleting the original', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Copy selected',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $second = app(AddObligation::class)->handle($user, $record, AddObligationData::fromInput([
        'direction' => Direction::Receivable->value,
        'subjectType' => SubjectType::Commitment->value,
        'doneCriteria' => 'Return the signed agreement',
    ], 'MYR'));

    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->call('selectObligation', $second->getKey())
        ->call('addAnotherLikeThis')
        ->assertRedirect(route('promises.create', $profile));

    $prefill = session('promise-prefill.'.$user->getKey().'.'.$profile->getKey());
    expect($prefill['direction'])->toBe(Direction::Receivable->value)
        ->and($prefill['subjectType'])->toBe(SubjectType::Commitment->value)
        ->and($prefill['doneCriteria'])->toBe('Return the signed agreement')
        ->and($record->obligations()->count())->toBe(2);
});

test('restart cannot discard the other parts of a multi-part promise', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Keep both commitments',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Commitment->value,
        'doneCriteria' => 'Send the documents',
    ], 'MYR'));
    $second = app(AddObligation::class)->handle($user, $record, AddObligationData::fromInput([
        'direction' => Direction::Receivable->value,
        'subjectType' => SubjectType::Commitment->value,
        'doneCriteria' => 'Sign the documents',
    ], 'MYR'));

    expect($record->canBeDeleted())->toBeTrue();
    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->call('selectObligation', $second->getKey())
        ->assertDontSee(__('promises.restart_promise'))
        ->call('restart')
        ->assertHasErrors('record');

    expect($record->fresh())->not->toBeNull()
        ->and($record->obligations()->count())->toBe(2);
});

test('malformed detail identifiers and foreign share rows fail closed before persistence', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Scoped detail controls',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $other = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Foreign share row',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $foreignId = $other->obligations()->firstOrFail()->getKey();
    foreach (['voidMovement', 'confirmProposedCharge', 'dismissProposedCharge', 'dismissReminder', 'snoozeReminder', 'removeGuarantor', 'revokeShare'] as $method) {
        Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])->call($method, 'malformed')->assertNotFound();
    }
    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])->call('addShareRow', $foreignId)->assertNotFound();
    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])->call('removeShareRow', $foreignId, 0)->assertNotFound();
});

test('non-money parts cannot acquire financial split shares through direct actions or detail controls', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Non-money shares',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Commitment->value,
        'doneCriteria' => 'Return the document',
    ], 'MYR'));
    $part = $record->obligations()->firstOrFail();
    $party = $record->partyLinks()->firstOrFail()->party;
    $data = SetObligationSharesData::fromInput(['shares' => [['partyId' => $party->getKey(), 'shareBps' => 10000]]]);

    expect(fn () => app(SetObligationShares::class)->handle($user, $part, $data))->toThrow(ValidationException::class);
    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->call('addShareRow', $part->getKey())->assertNotFound();
    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->call('saveShares', $part->getKey())->assertNotFound();

    expect($part->shares()->count())->toBe(0);
});

test('malformed share rows fail validation without removing the existing split', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Existing split',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $part = $record->obligations()->firstOrFail();
    $party = $record->partyLinks()->firstOrFail()->party;
    $data = SetObligationSharesData::fromInput(['shares' => [['partyId' => $party->getKey(), 'shareBps' => 10000]]]);
    app(SetObligationShares::class)->handle($user, $part, $data);
    $field = 'shareRows.'.$part->getKey().'.0.percentage';

    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->set($field, ['100'])
        ->call('saveShares', $part->getKey())
        ->assertHasErrors($field);

    expect($part->shares()->count())->toBe(1)
        ->and($part->shares()->firstOrFail()->share_bps)->toBe(10000);
});

test('share data rejects case variant duplicate party identifiers', function () {
    $id = '019a1e50-820a-7a12-a050-0bcf830acf21';

    expect(fn () => SetObligationSharesData::fromInput(['shares' => [
        ['partyId' => $id, 'shareBps' => 5000],
        ['partyId' => strtoupper($id), 'shareBps' => 5000],
    ]]))->toThrow(ValidationException::class);
});
