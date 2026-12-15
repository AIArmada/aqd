<?php

use App\Features\PromiseTracker\Actions\Data\CreateApiTokenData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\OffsetObligationsData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\RecordQuantityReturnData;
use App\Features\PromiseTracker\Actions\Data\SettleObligationData;
use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Actions\Money\OffsetObligations;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Money\VoidMovement;
use App\Features\PromiseTracker\Actions\Obligations\SettleObligation;
use App\Features\PromiseTracker\Actions\Profiles\CreateApiToken;
use App\Features\PromiseTracker\Actions\Quantities\ReturnQuantity;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Show as PromiseShow;
use App\Features\PromiseTracker\Models\ActivityEntry;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\SubmissionKey;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('money movement submission keys replay once, reject changed payloads and allow explicit new intent', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Idempotent payment',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $date = today($profile->timezone)->toDateString();
    $data = RecordMovementData::settlement(1000, 'MYR', $date, 'First payment');

    $first = app(RecordMoneyMovement::class)->handle($user, $obligation, $data, 'payment-key-1');
    $replay = app(RecordMoneyMovement::class)->handle($user, $obligation, $data, 'payment-key-1');

    expect($replay->getKey())->toBe($first->getKey())
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::Payment->value)->count())->toBe(1);

    expect(fn () => app(RecordMoneyMovement::class)->handle(
        $user,
        $obligation,
        RecordMovementData::settlement(1100, 'MYR', $date, 'First payment'),
        'payment-key-1',
    ))->toThrow(ValidationException::class);

    $second = app(RecordMoneyMovement::class)->handle($user, $obligation, $data, 'payment-key-2');

    expect($second->getKey())->not->toBe($first->getKey())
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::Payment->value)->count())->toBe(2);
});

test('a rolled back money write leaves no durable submission key', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Rollback payment',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $date = today($profile->timezone)->toDateString();

    $future = today($profile->timezone)->addDay()->toDateString();

    expect(fn () => app(RecordMoneyMovement::class)->handle(
        $user,
        $obligation,
        RecordMovementData::confirmed(1000, 'MYR', MoneyEntry::Payment, $future),
        'rollback-key',
    ))->toThrow(ValidationException::class);

    expect(SubmissionKey::query()->where('key', 'rollback-key')->exists())->toBeFalse()
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::Payment->value)->count())->toBe(0);

    $movement = app(RecordMoneyMovement::class)->handle(
        $user,
        $obligation,
        RecordMovementData::confirmed(1000, 'MYR', MoneyEntry::Payment, $date),
        'rollback-key',
    );

    expect($movement->amount_minor)->toBe(1000);
});

test('promise creation replays under the same submission key', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    $first = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Created once',
        'direction' => Direction::Receivable->value,
        'amount' => '25.00',
    ], 'MYR'), 'create-key-1');
    $replay = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Created once',
        'direction' => Direction::Receivable->value,
        'amount' => '25.00',
    ], 'MYR'), 'create-key-1');

    expect($replay->getKey())->toBe($first->getKey())
        ->and($profile->records()->count())->toBe(1);

    expect(fn () => app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Created once',
        'direction' => Direction::Receivable->value,
        'amount' => '26.00',
    ], 'MYR'), 'create-key-1'))->toThrow(ValidationException::class)
        ->and($profile->records()->count())->toBe(1);
});

test('settlement replays its original movements under the same submission key', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Settle once',
        'direction' => Direction::Payable->value,
        'amount' => '30.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();

    $first = app(SettleObligation::class)->handle($user, $obligation, SettleObligationData::fromInput(['note' => null]), 'settle-key-1');
    $count = $obligation->moneyMovements()->count();
    $replay = app(SettleObligation::class)->handle($user, $obligation, SettleObligationData::fromInput(['note' => null]), 'settle-key-1');

    expect($replay->map(fn (MoneyMovement $movement): string => (string) $movement->getKey())->all())
        ->toBe($first->map(fn (MoneyMovement $movement): string => (string) $movement->getKey())->all())
        ->and($obligation->moneyMovements()->count())->toBe($count);
});

test('void replays without a second activity entry and quantity returns replay once', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $moneyRecord = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Void once',
        'direction' => Direction::Payable->value,
        'amount' => '40.00',
    ], 'MYR'));
    $obligation = $moneyRecord->obligations->firstOrFail();
    $payment = app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement(
        500,
        'MYR',
        today($profile->timezone)->toDateString(),
    ), 'void-seed-payment');

    $first = app(VoidMovement::class)->handle($user, $payment, VoidMovementData::fromInput(['reason' => 'Entered twice']), 'void-key-1');
    $replay = app(VoidMovement::class)->handle($user, $payment, VoidMovementData::fromInput(['reason' => 'Entered twice']), 'void-key-1');

    expect($replay->getKey())->toBe($first->getKey())
        ->and(ActivityEntry::query()->where('action', 'money_movement_voided')->count())->toBe(1);

    $quantityRecord = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Return once',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Quantity->value,
        'quantityName' => 'Boxes',
        'quantityTotal' => '4',
        'quantityUnit' => 'boxes',
    ], 'MYR'));
    $quantityObligation = $quantityRecord->obligations->firstOrFail();
    $returnData = RecordQuantityReturnData::fromInput([
        'quantity' => '1',
        'returnedOn' => today($profile->timezone)->toDateString(),
        'note' => null,
    ]);

    $firstReturn = app(ReturnQuantity::class)->handle($user, $quantityObligation, $returnData, 'return-key-1');
    $replayReturn = app(ReturnQuantity::class)->handle($user, $quantityObligation, $returnData, 'return-key-1');

    expect($replayReturn->getKey())->toBe($firstReturn->getKey())
        ->and($quantityObligation->quantityReturns()->count())->toBe(1);
});

test('offset replays its linked pair under the same submission key', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $payable = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Offset pair',
        'direction' => Direction::Payable->value,
        'amount' => '20.00',
        'visibility' => RecordVisibility::Shared->value,
    ], 'MYR'))->obligations->sole();
    $receivable = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Offset pair',
        'direction' => Direction::Receivable->value,
        'amount' => '15.00',
        'visibility' => RecordVisibility::Shared->value,
    ], 'MYR'))->obligations->sole();
    $data = OffsetObligationsData::fromInput([
        'payableObligationId' => $payable->getKey(),
        'receivableObligationId' => $receivable->getKey(),
        'amount' => '5.00',
        'currency' => 'MYR',
        'occurredOn' => today($profile->timezone)->toDateString(),
        'agreementAttested' => true,
    ]);

    $first = app(OffsetObligations::class)->handle($user, $data, 'offset-key-1');
    $replay = app(OffsetObligations::class)->handle($user, $data, 'offset-key-1');

    expect($replay['payable']->getKey())->toBe($first['payable']->getKey())
        ->and($replay['receivable']->getKey())->toBe($first['receivable']->getKey())
        ->and(MoneyMovement::query()->where('entry', MoneyEntry::Offset->value)->count())->toBe(2);
});

test('submission keys are scoped to the actor and replay rechecks authorization', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::factory()->create([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Scoped submission',
        'direction' => Direction::Payable->value,
        'amount' => '80.00',
        'visibility' => RecordVisibility::Shared->value,
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $data = RecordMovementData::settlement(700, 'MYR', today($profile->timezone)->toDateString());

    app(RecordMoneyMovement::class)->handle($editor, $obligation, $data, 'scoped-key');

    $member->forceFill(['revoked_at' => now()])->save();

    expect(fn () => app(RecordMoneyMovement::class)->handle($editor, $obligation, $data, 'scoped-key'))
        ->toThrow(AuthorizationException::class)
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::Payment->value)->count())->toBe(1);

    $other = User::factory()->create();
    $otherProfile = $other->financialProfiles()->firstOrFail();
    $otherObligation = app(CreatePromise::class)->handle($other, $otherProfile, CreatePromiseData::fromInput([
        'partyName' => 'Other tenant',
        'direction' => Direction::Payable->value,
        'amount' => '80.00',
    ], 'MYR'))->obligations->firstOrFail();

    $otherMovement = app(RecordMoneyMovement::class)->handle($other, $otherObligation, $data, 'scoped-key');

    expect($otherMovement->amount_minor)->toBe(700)
        ->and($otherObligation->moneyMovements()->where('entry', MoneyEntry::Payment->value)->count())->toBe(1);

    $ownerMovement = app(RecordMoneyMovement::class)->handle($owner, $obligation, $data, 'scoped-key');

    expect($ownerMovement->getKey())->not->toBe($otherMovement->getKey())
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::Payment->value)->count())->toBe(2)
        ->and(SubmissionKey::query()->where('key', 'scoped-key')->count())->toBe(3);
});

test('api writes require an idempotency key and replay the original response', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $token = app(CreateApiToken::class)->handle($owner, $profile, CreateApiTokenData::fromInput(['name' => 'CLI']));
    $plainToken = (string) $token->getAttribute('plain_token');
    $payload = [
        'partyName' => 'API once',
        'direction' => Direction::Receivable->value,
        'subjectType' => SubjectType::Money->value,
        'amount' => '12.00',
    ];

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson('/api/v1/promises', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('errors.submission.0', __('promises.submission_key_required'));

    $first = $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->withHeader('Idempotency-Key', 'api-create-once')
        ->postJson('/api/v1/promises', $payload)
        ->assertCreated();

    $replay = $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->withHeader('Idempotency-Key', 'api-create-once')
        ->postJson('/api/v1/promises', $payload)
        ->assertCreated();

    expect($replay->json('data.id'))->toBe($first->json('data.id'))
        ->and($profile->records()->count())->toBe(1);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->withHeader('Idempotency-Key', 'api-create-once')
        ->postJson('/api/v1/promises', [...$payload, 'amount' => '13.00'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.submission.0', __('promises.submission_key_conflict'));
});

test('livewire payment form rotates its key after success and replays a retried submission', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Livewire retry',
        'direction' => Direction::Payable->value,
        'amount' => '50.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $key = (string) Str::uuid();
    $date = today($profile->timezone)->toDateString();

    $component = Livewire::actingAs($user)
        ->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->set('partialAmount', '5.00')
        ->set('paymentOccurredOn', $date)
        ->set('paymentSubmissionKey', $key)
        ->call('recordPartial')
        ->assertHasNoErrors();

    expect($component->get('paymentSubmissionKey'))->not->toBe($key)
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::Payment->value)->count())->toBe(1);

    $component->set('partialAmount', '5.00')
        ->set('paymentOccurredOn', $date)
        ->set('paymentSubmissionKey', $key)
        ->call('recordPartial')
        ->assertHasNoErrors();

    expect($obligation->moneyMovements()->where('entry', MoneyEntry::Payment->value)->count())->toBe(1);
});
