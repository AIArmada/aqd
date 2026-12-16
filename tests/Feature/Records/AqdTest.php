<?php

use App\Features\Aqd\Actions\Data\CompleteCommitmentData;
use App\Features\Aqd\Actions\Data\CorrectQuantityReturnData;
use App\Features\Aqd\Actions\Data\CreateRecordData;
use App\Features\Aqd\Actions\Data\RecordMovementData;
use App\Features\Aqd\Actions\Data\RecordQuantityReturnData;
use App\Features\Aqd\Actions\Data\SaveNoteData;
use App\Features\Aqd\Actions\Data\SettleObligationData;
use App\Features\Aqd\Actions\Data\VoidMovementData;
use App\Features\Aqd\Actions\Money\ConfirmProposedMovement;
use App\Features\Aqd\Actions\Money\RecordMoneyMovement;
use App\Features\Aqd\Actions\Money\VoidMovement;
use App\Features\Aqd\Actions\Obligations\CompleteCommitment;
use App\Features\Aqd\Actions\Obligations\SettleObligation;
use App\Features\Aqd\Actions\Quantities\CorrectQuantityReturn;
use App\Features\Aqd\Actions\Quantities\ReturnQuantity;
use App\Features\Aqd\Actions\Records\CreateRecord;
use App\Features\Aqd\Actions\Records\SaveNote;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Enums\MoneyEntry;
use App\Features\Aqd\Domain\Enums\MovementStatus;
use App\Features\Aqd\Domain\Enums\ObligationStatus;
use App\Features\Aqd\Domain\Enums\PartyKind;
use App\Features\Aqd\Domain\Enums\PartyRole;
use App\Features\Aqd\Domain\Enums\PartyStatus;
use App\Features\Aqd\Domain\Enums\SubjectType;
use App\Features\Aqd\Domain\Money\Money;
use App\Features\Aqd\Domain\Queries\MoneyBalanceQuery;
use App\Features\Aqd\Domain\Queries\OutstandingBalance;
use App\Features\Aqd\Domain\Queries\OutstandingQuantity;
use App\Features\Aqd\Domain\Queries\PartyExposure;
use App\Features\Aqd\Domain\Queries\ProfileTotals;
use App\Features\Aqd\EntryPoints\Livewire\Parties\Index as PeopleComponent;
use App\Features\Aqd\EntryPoints\Livewire\Records\Create as CreateRecordComponent;
use App\Features\Aqd\EntryPoints\Livewire\Records\Show as ShowRecordComponent;
use App\Features\Aqd\Models\ActivityEntry;
use App\Features\Aqd\Models\CommitmentSubject;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\MoneyMovement;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\QuantityReturn;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('guests cannot open a profile record list', function () {
    $profile = FinancialProfile::factory()->create();

    $this->get(route('records.index', $profile))->assertRedirect(route('login'));
});

test('people is nested under an accessible profile', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    $this->actingAs($owner)
        ->get(route('people.index', $profile))
        ->assertOk();

    $this->actingAs($otherUser)
        ->get(route('people.index', $profile))
        ->assertNotFound();
});

test('people creation uses the typed party kind through the action', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $this->actingAs($user);

    Livewire::test(PeopleComponent::class, ['profile' => $profile])
        ->set('name', 'Northwind')
        ->set('kind', PartyKind::Organization->value)
        ->call('save');

    $this->assertDatabaseHas('parties', [
        'profile_id' => $profile->getKey(),
        'display_name' => 'Northwind',
        'kind' => PartyKind::Organization->value,
    ]);
});

test('a user can save a payable record through the shared livewire action', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $this->actingAs($user);

    Livewire::test(CreateRecordComponent::class, ['profile' => $profile])
        ->set('partyName', 'Ali')
        ->set('direction', 'payable')
        ->set('amount', '50.00')
        ->set('note', 'Lunch advance')
        ->call('save')
        ->assertRedirect();

    $record = Record::query()->firstOrFail();
    $obligation = Obligation::query()->firstOrFail();

    $this->assertDatabaseHas('parties', ['display_name' => 'Ali', 'status' => 'active']);
    $this->assertDatabaseHas('money_movements', [
        'obligation_id' => $obligation->id,
        'entry' => MoneyEntry::OpeningBalance->value,
        'amount_minor' => 5000,
        'currency' => 'MYR',
        'status' => MovementStatus::Confirmed->value,
    ]);
    $this->assertDatabaseHas('activity_entries', [
        'subject_type' => Record::class,
        'subject_id' => $record->id,
        'action' => 'record_created',
    ]);

    $this->get(route('records.index', $profile))
        ->assertOk()
        ->assertSee('50.00')
        ->assertSee('You owe them');
});

test('counterparty resolution reuses an active exact match case insensitively', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $party = $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => 'Aminah',
        'status' => PartyStatus::Active,
    ]);
    $this->actingAs($user);

    app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => '  aminah ',
        'visibility' => 'shared',
        'partyId' => null,
        'direction' => Direction::Receivable->value,
        'amount' => '10.00',
        'dueOn' => null,
        'note' => null,
    ], 'MYR'));

    expect($profile->parties()->count())->toBe(1);
    $this->assertDatabaseHas('record_parties', [
        'party_id' => $party->id,
        'role' => PartyRole::Counterparty->value,
        'is_primary' => true,
    ]);
});

test('partial and full settlement derive status and balance from confirmed movements', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $this->actingAs($user);
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Nadia',
        'partyId' => null,
        'direction' => Direction::Receivable->value,
        'amount' => '100.00',
        'dueOn' => null,
        'note' => null,
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();

    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement(2550, 'MYR', today()->toDateString(), 'First instalment'));

    expect(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe(['MYR' => 7450])
        ->and($obligation->fresh()->status)->toBe(ObligationStatus::Open);

    app(SettleObligation::class)->handle($user, $obligation->fresh(), SettleObligationData::fromInput([]));

    expect(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe(['MYR' => 0])
        ->and($obligation->fresh()->status)->toBe(ObligationStatus::Settled);
});

test('a new advance reopens a settled record', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $this->actingAs($user);
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Reopened record',
        'partyId' => null,
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'dueOn' => null,
        'note' => null,
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();

    app(SettleObligation::class)->handle($user, $obligation, SettleObligationData::fromInput([]));
    expect($obligation->fresh()->status)->toBe(ObligationStatus::Settled);

    app(RecordMoneyMovement::class)->handle($user, $obligation->fresh(), RecordMovementData::confirmed(
        1000,
        'MYR',
        MoneyEntry::Advance,
        today()->toDateString(),
    ));

    expect($obligation->fresh()->status)->toBe(ObligationStatus::Open)
        ->and(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe(['MYR' => 1000]);
});

test('an overpayment reverses the current position without a dashboard special case', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $this->actingAs($user);
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Farah',
        'partyId' => null,
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'dueOn' => null,
        'note' => null,
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();

    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(
        15000,
        'MYR',
        MoneyEntry::Payment,
        today()->toDateString(),
        null,
        allowOverpayment: true,
    ));

    expect(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe(['MYR' => -5000]);
    $this->get(route('records.show', [$profile, $record]))
        ->assertOk()
        ->assertSee('They owe you');
});

test('voiding a movement keeps the movement and records the correction', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $this->actingAs($user);
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Johan',
        'partyId' => null,
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'dueOn' => null,
        'note' => null,
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $movement = app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement(2500, 'MYR', today()->toDateString()));

    app(VoidMovement::class)->handle($user, $movement, VoidMovementData::fromInput(['reason' => 'Wrong amount']));

    $this->assertDatabaseHas('money_movements', [
        'id' => $movement->id,
        'status' => MovementStatus::Voided->value,
        'void_reason' => 'Wrong amount',
    ]);
    $this->assertDatabaseHas('activity_entries', [
        'subject_id' => $movement->id,
        'action' => 'money_movement_voided',
    ]);
    expect(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe(['MYR' => 10000]);
    expect($obligation->fresh()->status)->toBe(ObligationStatus::Open);
});

test('a record from another profile is not found through scoped binding', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($owner, $profile, CreateRecordData::fromInput([
        'partyName' => 'Private person',
        'partyId' => null,
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'dueOn' => null,
        'note' => null,
    ], 'MYR'));

    $this->actingAs($otherUser)
        ->get(route('records.show', [$profile, $record]))
        ->assertNotFound();
});

test('a user cannot resolve a record from another accessible profile under the wrong profile URL', function () {
    $user = User::factory()->create();
    $firstProfile = $user->financialProfiles()->firstOrFail();
    $secondProfile = $user->financialProfiles()->create([
        'name' => 'Second profile',
        'base_currency' => 'MYR',
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);
    $record = $secondProfile->records()->create([
        'created_by' => $user->getKey(),
        'title' => 'Second profile record',
        'note' => null,
        'is_archived' => false,
    ]);

    $this->actingAs($user)
        ->get(route('records.show', [$firstProfile, $record]))
        ->assertNotFound();
});

test('movements in another currency are rejected instead of creating a second balance', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $this->actingAs($user);
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Multicurrency person',
        'partyId' => null,
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'dueOn' => null,
        'note' => null,
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();

    expect(fn () => app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(
        5000,
        'USD',
        MoneyEntry::Advance,
        today()->toDateString(),
        null,
    )))->toThrow(ValidationException::class);

    expect(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe(['MYR' => 10000]);
});

test('money parsing rejects fractional values for zero decimal currencies', function () {
    expect(fn () => Money::parseMajor('10.50', 'JPY'))
        ->toThrow(InvalidArgumentException::class, 'JPY supports 0 decimal places.');
});

test('notes, quantity returns, and commitment completion use dedicated actions', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $this->actingAs($user);

    $record = $profile->records()->create(['created_by' => $user->getKey(), 'title' => 'Action coverage', 'note' => null, 'is_archived' => false]);
    $quantityObligation = $record->obligations()->create([
        'direction' => Direction::Receivable,
        'title' => 'Quantity return',
        'status' => ObligationStatus::Open,
        'subject_type' => SubjectType::Quantity,
    ]);
    $quantityObligation->quantitySubject()->create([
        'name' => 'Books',
        'total' => '3.0000',
        'unit' => 'items',
        'is_fractionable' => false,
    ]);
    $commitmentObligation = $record->obligations()->create([
        'direction' => Direction::Payable,
        'title' => 'Commitment completion',
        'status' => ObligationStatus::Open,
        'subject_type' => SubjectType::Commitment,
    ]);
    $commitmentObligation->commitmentSubject()->create(['done_criteria' => 'Send the files.']);

    app(SaveNote::class)->handle($user, $record, SaveNoteData::fromInput(['note' => 'Updated context.']));
    $return = app(ReturnQuantity::class)->handle($user, $quantityObligation, RecordQuantityReturnData::fromInput([
        'quantity' => '3',
        'returnedOn' => today()->toDateString(),
        'note' => 'All returned.',
    ]));
    $commitment = app(CompleteCommitment::class)->handle($user, $commitmentObligation, CompleteCommitmentData::fromInput([
        'note' => 'Files sent.',
    ]));

    expect($record->fresh()->note)->toBe('Updated context.')
        ->and($return)->toBeInstanceOf(QuantityReturn::class)
        ->and(app(OutstandingQuantity::class)->forObligation($quantityObligation->fresh()))->toMatchArray([
            'total' => '3.0000',
            'returned' => '3.0000',
            'remaining' => '0.0000',
        ])
        ->and($quantityObligation->fresh()->status)->toBe(ObligationStatus::Settled)
        ->and($commitment)->toBeInstanceOf(CommitmentSubject::class)
        ->and($commitmentObligation->fresh()->status)->toBe(ObligationStatus::Settled)
        ->and(ActivityEntry::query()->where('profile_id', $profile->getKey())->whereIn('action', [
            'record_note_saved',
            'quantity_return_recorded',
            'commitment_completed',
        ])->count())->toBe(3);
});

test('quantity corrections void the original and append a replacement', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = $profile->records()->create(['created_by' => $user->getKey(), 'title' => 'Quantity correction', 'note' => null, 'is_archived' => false]);
    $obligation = $record->obligations()->create([
        'direction' => Direction::Payable,
        'title' => $record->title,
        'status' => ObligationStatus::Open,
        'subject_type' => SubjectType::Quantity,
    ]);
    $obligation->quantitySubject()->create([
        'name' => 'Camera',
        'total' => '2.0000',
        'unit' => 'items',
        'is_fractionable' => false,
    ]);

    $return = app(ReturnQuantity::class)->handle($user, $obligation, RecordQuantityReturnData::fromInput([
        'quantity' => '2',
        'returnedOn' => today()->toDateString(),
        'note' => 'Original count.',
    ]));
    $replacement = app(CorrectQuantityReturn::class)->handle($user, $return, CorrectQuantityReturnData::fromInput([
        'quantity' => '1',
        'returnedOn' => today()->toDateString(),
        'note' => 'Corrected count.',
        'reason' => 'One item was missing.',
    ]));

    expect($replacement->id)->not->toBe($return->id)
        ->and($return->fresh()->status)->toBe(MovementStatus::Voided)
        ->and(app(OutstandingQuantity::class)->forObligation($obligation->fresh())['remaining'])->toBe('1.0000')
        ->and($obligation->fresh()->status)->toBe(ObligationStatus::Open);
});

test('payment capture preserves the chosen historical date and rejects a future date', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Historical payment',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $past = today($profile->timezone)->subDays(2)->toDateString();
    $future = today($profile->timezone)->addDay()->toDateString();

    Livewire::actingAs($user)->test(ShowRecordComponent::class, ['profile' => $profile, 'record' => $record])
        ->set('partialAmount', '10.00')
        ->set('paymentOccurredOn', $future)
        ->call('recordPartial')
        ->assertHasErrors('occurredOn')
        ->set('paymentOccurredOn', $past)
        ->call('recordPartial')
        ->assertHasNoErrors();

    $movement = $obligation->moneyMovements()->where('entry', MoneyEntry::Payment->value)->sole();
    expect($movement->occurred_on->toDateString())->toBe($past)
        ->and($movement->amount_minor)->toBe(1000);
});

test('full settlement refreshes a previously cached balance and uses the workspace date', function () {
    $this->travelTo(Carbon::parse('2026-05-20 16:30:00', 'UTC'));
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Fresh settlement',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $balances = app(OutstandingBalance::class);
    expect($balances->forObligation($obligation))->toBe(['MYR' => 10000]);

    MoneyMovement::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 3000,
        'currency' => 'MYR',
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);

    $action = app(SettleObligation::class);
    $settlement = $action->handle($user, $obligation, SettleObligationData::fromInput([]))->sole();
    expect($settlement->amount_minor)->toBe(7000)
        ->and($settlement->occurred_on->toDateString())->toBe('2026-05-21')
        ->and($balances->forObligation($obligation))->toBe(['MYR' => 0])
        ->and($action->handle($user, $obligation, SettleObligationData::fromInput([])))->toBeEmpty();

    $outsider = User::factory()->create();
    expect(fn () => $action->handle($outsider, $obligation, SettleObligationData::fromInput([])))->toThrow(AuthorizationException::class);
    expect($obligation->moneyMovements()->count())->toBe(3);
});

test('confirmed and proposed movements cannot overflow the outstanding balance', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Maximum balance',
        'direction' => Direction::Payable->value,
        'amount' => '92233720368547758.07',
    ], 'MYR'));
    $obligation = $record->obligations()->firstOrFail();
    $writer = app(RecordMoneyMovement::class);
    $date = today($profile->timezone)->toDateString();

    expect(fn () => $writer->handle($user, $obligation, RecordMovementData::confirmed(1, 'MYR', MoneyEntry::Advance, $date)))
        ->toThrow(ValidationException::class);
    expect($obligation->moneyMovements()->count())->toBe(1);

    $proposal = MoneyMovement::factory()->proposed()->create([
        'obligation_id' => $obligation->getKey(),
        'entry' => MoneyEntry::Advance,
        'currency' => 'MYR',
        'amount_minor' => 1,
        'recorded_by' => $user->getKey(),
    ]);
    expect(fn () => app(ConfirmProposedMovement::class)->handle($user, $proposal))->toThrow(ValidationException::class);
    expect($proposal->fresh()->status)->toBe(MovementStatus::Proposed)
        ->and(app(MoneyBalanceQuery::class)->forObligation($obligation))->toBe(['MYR' => PHP_INT_MAX]);
});

test('voiding a movement cannot produce an out of range outstanding balance', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Maximum reversal',
        'direction' => Direction::Payable->value,
        'amount' => '92233720368547758.07',
    ], 'MYR'));
    $obligation = $record->obligations()->firstOrFail();
    $writer = app(RecordMoneyMovement::class);
    $date = today($profile->timezone)->toDateString();
    $payment = $writer->handle($user, $obligation, RecordMovementData::settlement(1, 'MYR', $date));
    $writer->handle($user, $obligation, RecordMovementData::confirmed(1, 'MYR', MoneyEntry::AdjustmentUp, $date));

    expect(fn () => app(VoidMovement::class)->handle($user, $payment, VoidMovementData::fromInput(['reason' => 'Incorrect payment'])))
        ->toThrow(ValidationException::class);
    expect($payment->fresh()->status)->toBe(MovementStatus::Confirmed)
        ->and(app(MoneyBalanceQuery::class)->forObligation($obligation))->toBe(['MYR' => PHP_INT_MAX]);
});

test('profile and counterparty totals fail explicitly rather than silently saturating', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    foreach (['92233720368547758.07', '0.01'] as $amount) {
        app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
            'partyName' => 'Aggregate counterparty',
            'direction' => Direction::Payable->value,
            'amount' => $amount,
        ], 'MYR'));
    }

    expect(fn () => app(ProfileTotals::class)->forProfile($profile, $user))->toThrow(OverflowException::class)
        ->and(fn () => app(PartyExposure::class)->forParty($profile->parties()->sole(), $user))->toThrow(OverflowException::class);

    $this->actingAs($user)->getJson(route('records.index', $profile))
        ->assertUnprocessable()
        ->assertJsonPath('message', __('records.money_range_exceeded'));
});

test('archived quantity records reject returns and corrections without changing history', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Archived quantity',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Quantity->value,
        'quantityName' => 'Books',
        'quantityTotal' => '3',
        'quantityUnit' => 'items',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $date = today($profile->timezone)->toDateString();
    $data = RecordQuantityReturnData::fromInput(['quantity' => '1', 'returnedOn' => $date, 'note' => null]);
    $original = app(ReturnQuantity::class)->handle($user, $obligation, $data);
    $record->forceFill(['is_archived' => true])->save();

    expect(fn () => app(ReturnQuantity::class)->handle($user, $obligation, $data))->toThrow(ValidationException::class)
        ->and(fn () => app(CorrectQuantityReturn::class)->handle($user, $original, CorrectQuantityReturnData::fromInput([
            'quantity' => '2', 'returnedOn' => $date, 'note' => null, 'reason' => 'Count correction',
        ])))->toThrow(ValidationException::class)
        ->and($obligation->quantityReturns()->count())->toBe(1)
        ->and($original->fresh()->status)->toBe(MovementStatus::Confirmed)
        ->and(app(OutstandingQuantity::class)->forObligation($obligation->fresh())['remaining'])->toBe('2.0000');
});
