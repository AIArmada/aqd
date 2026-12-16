<?php

use App\Features\Aqd\Actions\Data\CreateApiTokenData;
use App\Features\Aqd\Actions\Data\CreateRecordData;
use App\Features\Aqd\Actions\Data\SetExchangeRateData;
use App\Features\Aqd\Actions\Data\UpdateRecordDetailsData;
use App\Features\Aqd\Actions\Profiles\CreateApiToken;
use App\Features\Aqd\Actions\Profiles\SetExchangeRate;
use App\Features\Aqd\Actions\Records\CreateRecord;
use App\Features\Aqd\Actions\Records\DeleteRecord;
use App\Features\Aqd\Actions\Records\UpdateRecordDetails;
use App\Features\Aqd\Domain\Enums\ApiTokenAbility;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Enums\MemberRole;
use App\Features\Aqd\Domain\Enums\MovementStatus;
use App\Features\Aqd\Domain\Enums\ObligationStatus;
use App\Features\Aqd\Domain\Enums\SubjectType;
use App\Features\Aqd\Domain\Queries\ConvertedView;
use App\Features\Aqd\Models\ApiToken;
use App\Features\Aqd\Models\Attachment;
use App\Features\Aqd\Models\MoneyMovement;
use App\Features\Aqd\Models\ProfileMember;
use App\Features\Aqd\Models\QuantityReturn;
use App\Features\Aqd\Models\RecordShare;
use App\Features\Aqd\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

test('read-only API tokens cannot write', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $token = app(CreateApiToken::class)->handle($owner, $profile, CreateApiTokenData::fromInput([
        'name' => 'Read-only CLI',
        'abilities' => [ApiTokenAbility::Read->value],
    ]));
    $plainToken = (string) $token->getAttribute('plain_token');

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/v1/records')
        ->assertOk();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson('/api/v1/records', [
            'partyName' => 'Blocked write',
            'direction' => Direction::Payable->value,
            'subjectType' => SubjectType::Money->value,
            'amount' => '1.00',
        ])
        ->assertForbidden();
});

test('FX display conversion uses decimal arithmetic', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Exact FX',
        'direction' => Direction::Payable->value,
        'amount' => '1.00',
    ], 'MYR'));
    app(SetExchangeRate::class)->handle($user, $profile, SetExchangeRateData::fromInput([
        'from' => 'MYR',
        'to' => 'USD',
        'rate' => '1.005',
        'ratedOn' => today()->toDateString(),
        'source' => 'test',
    ]));

    expect(app(ConvertedView::class)->forProfile($profile, 'USD', $user)['to_pay']['amount_minor'])
        ->toBe(101);
});

test('the home route resolves an accessible member profile', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);

    $this->actingAs($viewer)
        ->get(route('home'))
        ->assertRedirect(route('today.index', ['profile' => $profile]));
});

test('record details can change title and a past due date without changing ledger fields', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = $profile->records()->create(['created_by' => $user->getKey(), 'title' => 'Original record', 'note' => null, 'is_archived' => false]);
    $obligation = $record->obligations()->create([
        'direction' => Direction::Payable,
        'title' => $record->title,
        'status' => ObligationStatus::Open,
        'subject_type' => SubjectType::Commitment,
        'due_on' => today()->addDay(),
    ]);
    $obligation->commitmentSubject()->create(['done_criteria' => 'Send the files.']);

    app(UpdateRecordDetails::class)->handle($user, $record, UpdateRecordDetailsData::fromInput([
        'record_id' => $record->getKey(),
        'obligation_id' => $obligation->getKey(),
        'title' => 'Renegotiated record',
        'due_on' => today()->subDay()->toDateString(),
    ]));

    expect($record->fresh()->title)->toBe('Renegotiated record')
        ->and($obligation->fresh()->title)->toBe('Renegotiated record')
        ->and($obligation->fresh()->due_on->toDateString())->toBe(today()->subDay()->toDateString());
    $this->assertDatabaseHas('activity_entries', [
        'profile_id' => $profile->getKey(),
        'subject_id' => $record->getKey(),
        'action' => 'record_details_updated',
    ]);
});

test('record title and due date can change after a confirmed movement without changing the ledger', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => 'Locked details',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));

    $obligation = $record->obligations->firstOrFail();
    $amountBefore = $obligation->moneyMovements()->firstOrFail()->amount_minor;
    app(UpdateRecordDetails::class)->handle($user, $record, UpdateRecordDetailsData::fromInput([
        'recordId' => $record->getKey(),
        'obligationId' => $obligation->getKey(),
        'title' => 'Renegotiated details',
        'dueOn' => today()->addDays(10)->toDateString(),
    ]));

    expect($record->fresh()->title)->toBe('Renegotiated details')
        ->and($obligation->fresh()->due_on->toDateString())->toBe(today()->addDays(10)->toDateString())
        ->and($obligation->moneyMovements()->firstOrFail()->amount_minor)->toBe($amountBefore);
    $this->assertDatabaseHas('activity_entries', [
        'subject_id' => $record->getKey(),
        'action' => 'record_details_updated',
    ]);
});

test('a record without protected history can be deleted', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = $profile->records()->create(['created_by' => $user->getKey(), 'title' => 'Delete me', 'note' => null, 'is_archived' => false]);
    $obligation = $record->obligations()->create([
        'direction' => Direction::Payable,
        'title' => $record->title,
        'status' => ObligationStatus::Open,
        'subject_type' => SubjectType::Commitment,
    ]);
    $obligation->commitmentSubject()->create(['done_criteria' => 'Complete it.']);

    expect($record->canBeDeleted())->toBeTrue();
    app(DeleteRecord::class)->handle($user, $record);

    $this->assertDatabaseMissing('records', ['id' => $record->getKey()]);
    $this->assertDatabaseHas('activity_entries', [
        'profile_id' => $profile->getKey(),
        'subject_id' => $record->getKey(),
        'action' => 'record_deleted',
    ]);
});

test('record deletion is blocked by each protected child type', function (string $protectedBy) {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = $profile->records()->create(['created_by' => $user->getKey(), 'title' => 'Protected record', 'note' => null, 'is_archived' => false]);

    if (in_array($protectedBy, ['movement', 'voided movement'], true)) {
        $obligation = $record->obligations()->create([
            'direction' => Direction::Payable,
            'title' => $record->title,
            'status' => ObligationStatus::Open,
            'subject_type' => SubjectType::Money,
        ]);
        $obligation->moneySubject()->create(['currency' => 'MYR']);
        MoneyMovement::factory()->create([
            'obligation_id' => $obligation->getKey(),
            'recorded_by' => $user->getKey(),
            'status' => $protectedBy === 'voided movement' ? MovementStatus::Voided : MovementStatus::Confirmed,
        ]);
    } elseif ($protectedBy === 'return') {
        $obligation = $record->obligations()->create([
            'direction' => Direction::Payable,
            'title' => $record->title,
            'status' => ObligationStatus::Open,
            'subject_type' => SubjectType::Quantity,
        ]);
        $obligation->quantitySubject()->create([
            'name' => 'Camera',
            'total' => '1.0000',
            'unit' => 'item',
            'is_fractionable' => false,
        ]);
        QuantityReturn::factory()->create([
            'obligation_id' => $obligation->getKey(),
            'recorded_by' => $user->getKey(),
        ]);
    } elseif (in_array($protectedBy, ['acknowledgement', 'dispute'], true)) {
        RecordShare::factory()->create([
            'record_id' => $record->getKey(),
            'created_by' => $user->getKey(),
            'revoked_at' => now(),
            'acknowledged_at' => $protectedBy === 'acknowledgement' ? now() : null,
            'disputed_at' => $protectedBy === 'dispute' ? now() : null,
        ]);
    } else {
        Attachment::factory()->create([
            'attachable_id' => $record->getKey(),
            'profile_id' => $profile->getKey(),
            'recorded_by' => $user->getKey(),
        ]);
    }

    expect($record->fresh()->canBeDeleted())->toBeFalse();
    expect(fn () => app(DeleteRecord::class)->handle($user, $record->fresh()))
        ->toThrow(ValidationException::class);
    $this->assertDatabaseHas('records', ['id' => $record->getKey()]);
})->with(['movement', 'voided movement', 'return', 'attachment', 'acknowledgement', 'dispute']);

test('a user cannot delete a record from another profile', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $record = $owner->financialProfiles()->firstOrFail()->records()->create([
        'created_by' => $owner->getKey(),
        'title' => 'Private record',
        'note' => null,
        'is_archived' => false,
    ]);

    expect(fn () => app(DeleteRecord::class)->handle($other, $record))
        ->toThrow(AuthorizationException::class);
});

test('a record route cannot cross profile tenancy', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = $profile->records()->create([
        'created_by' => $owner->getKey(),
        'title' => 'Private record',
        'note' => null,
        'is_archived' => false,
    ]);

    $this->actingAs($other)
        ->get(route('records.show', [$profile, $record]))
        ->assertNotFound();
});

test('movement API does not disclose private obligations to a workspace owner', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
    ]);
    $record = app(CreateRecord::class)->handle($editor, $profile, CreateRecordData::fromInput([
        'partyName' => 'Private API counterparty',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $money = $record->obligations->firstOrFail();
    $commitment = $record->obligations()->create([
        'direction' => Direction::Payable,
        'title' => 'Private commitment',
        'status' => ObligationStatus::Open,
        'subject_type' => SubjectType::Commitment,
    ]);
    $commitment->commitmentSubject()->create(['done_criteria' => 'Finish privately.']);
    $token = app(CreateApiToken::class)->handle($owner, $profile, CreateApiTokenData::fromInput(['name' => 'Owner CLI']));
    $this->withHeader('Authorization', 'Bearer '.(string) $token->getAttribute('plain_token'))
        ->getJson('/api/v1/records')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    foreach ([$money, $commitment] as $obligation) {
        $this->postJson('/api/v1/records/'.$obligation->getKey().'/movements', ['amount' => '1.00'])
            ->assertNotFound();
    }

    expect($money->moneyMovements()->count())->toBe(1);
});

test('owner API credentials expire at the issued boundary and cannot be used again', function () {
    $this->travelTo(now()->startOfSecond());
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $token = app(CreateApiToken::class)->handle($owner, $profile, CreateApiTokenData::fromInput(['name' => 'Expiring integration']));
    $plainToken = (string) $token->getAttribute('plain_token');
    expect($token->expires_at->equalTo(now()->addDays(ApiToken::LIFETIME_DAYS)))->toBeTrue()
        ->and($token->toArray())->not->toHaveKey('token_hash')
        ->and($token->toArray())->not->toHaveKey('plain_token');

    $this->withHeader('Authorization', 'Bearer '.$plainToken)->getJson('/api/v1/records')->assertOk();
    $this->travelTo($token->expires_at);
    $this->getJson('/api/v1/records')->assertUnauthorized();
    $this->postJson('/api/v1/records', [
        'partyName' => 'Expired token write',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ])->assertUnauthorized();
    expect($profile->records()->count())->toBe(0);
});
