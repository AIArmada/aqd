<?php

use App\Features\Aqd\Actions\Data\CreateRecordData;
use App\Features\Aqd\Actions\Records\CreateRecord;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Queries\RecordShowData;
use App\Features\Aqd\EntryPoints\Livewire\Records\Create as CreateRecordComponent;
use App\Features\Aqd\EntryPoints\Livewire\Records\Index as RecordsIndex;
use App\Features\Aqd\EntryPoints\Livewire\Records\Show as RecordShow;
use App\Features\Aqd\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('purpose becomes the record and obligation title while the party remains available as identity', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Ali',
        'purpose' => 'Laptop repair',
        'direction' => Direction::Payable->value,
        'amount' => '75.00',
    ], 'MYR'));

    expect($record->title)->toBe('Laptop repair')
        ->and($record->obligations->firstOrFail()->title)->toBe('Laptop repair')
        ->and($record->counterparties()->firstOrFail()->display_name)->toBe('Ali');

    $prefill = app(RecordShowData::class)->prefill($record, $record->obligations->firstOrFail()->getKey());
    expect($prefill['partyName'])->toBe('Ali')
        ->and($prefill['partyId'])->toBe($record->counterparties()->firstOrFail()->getKey())
        ->and($prefill['purpose'])->toBe('Laptop repair')
        ->and($prefill['currency'])->toBe('MYR');

    Livewire::actingAs($user)
        ->test(RecordShow::class, ['profile' => $profile, 'record' => $record])
        ->call('addAnotherLikeThis')
        ->assertRedirect(route('records.create', ['profile' => $profile]));
    expect(session()->get('record-prefill.'.$user->getKey().'.'.$profile->getKey()))->toBe($prefill);

    Livewire::actingAs($user)
        ->test(RecordsIndex::class, ['profile' => $profile])
        ->assertSee('Laptop repair')
        ->assertSee('Ali');

    session()->put('record-prefill.'.$user->getKey().'.'.$profile->getKey(), $prefill);
    Livewire::actingAs($user)
        ->test(CreateRecordComponent::class, ['profile' => $profile])
        ->assertSet('partyName', 'Ali')
        ->assertSet('partyId', $prefill['partyId'])
        ->assertSet('purpose', 'Laptop repair')
        ->assertSet('currency', 'MYR');
    expect(session()->has('record-prefill.'.$user->getKey().'.'.$profile->getKey()))->toBeFalse();
});

test('purpose defaults to the counterparty name when omitted', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Nadia',
        'purpose' => '  ',
        'direction' => Direction::Receivable->value,
        'amount' => '20.00',
    ], 'MYR'));

    expect($record->title)->toBe('Nadia')
        ->and($record->obligations->firstOrFail()->title)->toBe('Nadia');
});
