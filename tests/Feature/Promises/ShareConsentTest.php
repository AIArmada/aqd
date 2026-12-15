<?php

use App\Features\PromiseTracker\Actions\Data\AcknowledgeShareData;
use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Money\GenerateCharges;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Obligations\AddObligation;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\AcknowledgeShare;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\RevokeRecordShare;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\InstalmentStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Domain\Queries\RecordShareView;
use App\Features\PromiseTracker\EntryPoints\Livewire\Notifications\NotificationCenter;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Show as PromiseShow;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ShareAcknowledged;
use App\Features\PromiseTracker\Notifications\ShareDisputed;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('public share routes are throttled and do not require authentication', function () {
    $routes = app('router')->getRoutes();

    expect($routes->getByName('shares.show')?->getAction('middleware'))
        ->toContain('throttle:30,1')
        ->and($routes->getByName('shares.acknowledge')?->getAction('middleware'))
        ->toContain('throttle:10,1')
        ->and($routes->getByName('shares.dispute')?->getAction('middleware'))
        ->toContain('throttle:10,1');
});

test('share page exposes confirmed history and terms without private evidence names or record notes', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Shared terms',
        'direction' => Direction::Payable->value,
        'amount' => '50.00',
        'note' => 'Private internal note',
    ], 'MYR'));
    app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Unrelated promise',
        'direction' => Direction::Receivable->value,
        'amount' => '30.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'manual',
        'kind' => 'profit',
        'basis' => 'fixed_total',
        'grace_days' => 5,
        'cap_minor' => 10000,
        'total_payable_minor' => 6000,
        'penalty_kind' => 'percent_of_overdue',
        'penalty_value' => 250,
        'allocation_order' => 'principal_first',
    ]);
    $attachment = Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $record->getMorphClass(),
        'attachable_id' => $record->getKey(),
        'recorded_by' => $owner->getKey(),
        'original_name' => 'agreement.pdf',
    ]);
    $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::InterestCharge,
        'amount_minor' => 1000,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => 'proposed',
        'note' => 'Proposed charge must stay hidden',
        'recorded_by' => $owner->getKey(),
    ]);
    $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::Fee,
        'amount_minor' => 1000,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Confirmed,
        'note' => 'Confirmed fee note',
        'recorded_by' => $owner->getKey(),
    ]);
    $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 2000,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Confirmed,
        'note' => 'Confirmed payment note',
        'recorded_by' => $owner->getKey(),
    ]);
    $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::Fee,
        'amount_minor' => 500,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Voided,
        'note' => 'Voided charge note must stay hidden',
        'recorded_by' => $owner->getKey(),
    ]);
    $obligation->instalments()->create([
        'sequence' => 1,
        'due_on' => today()->addDay()->toDateString(),
        'amount_minor' => 3000,
        'currency' => 'MYR',
        'paid_minor' => 500,
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));

    $response = $this->get(route('shares.show', ['token' => $share['token']]));
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
    $response->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertSee('Shared terms')
        ->assertSee('owes you')
        ->assertDontSee('You owe them')
        ->assertSee('Balance breakdown')
        ->assertSee('Borrowed')
        ->assertSee('Charges')
        ->assertSee('Net settled')
        ->assertSee('Unpaid principal')
        ->assertSee('Unpaid charges')
        ->assertSee('Instalments')
        ->assertSee('Instalment 1')
        ->assertSee('Pending')
        ->assertSee('Total payable')
        ->assertSee('fixed total, agreed upfront')
        ->assertSee('Grace period: 5 days')
        ->assertSee('Lifetime cap:')
        ->assertSee('Percentage penalty on overdue amount: 2.50%')
        ->assertDontSee('agreement.pdf')
        ->assertSee('Acknowledge this promise')
        ->assertSee('It does not authorize or post any charge or payment.')
        ->assertDontSee('Private internal note')
        ->assertDontSee('Unrelated promise')
        ->assertDontSee('Proposed charge must stay hidden')
        ->assertDontSee('Voided charge note must stay hidden')
        ->assertDontSee('interest_charge')
        ->assertDontSee('attachments.download')
        ->assertDontSee($attachment->link_url);

    Livewire::actingAs($owner)
        ->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->assertSee('Fixed total, agreed upfront');
});

test('share pages translate stored flat and reducing-simple charge bases', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Shared basis',
        'direction' => Direction::Payable->value,
        'amount' => '50.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $terms = ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'manual',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.01500000',
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));

    $this->get(route('shares.show', ['token' => $share['token']]))
        ->assertOk()
        ->assertSee('Flat')
        ->assertDontSee('share.charge_bases.flat');

    $terms->forceFill(['basis' => 'reducing_simple'])->save();
    $this->get(route('shares.show', ['token' => $share['token'], 'lang' => 'ms']))
        ->assertOk()
        ->assertSee('Baki berkurang mudah')
        ->assertDontSee('share.charge_bases.reducing_simple');
});

test('unverified guest acknowledgement preserves evidence without authorizing or posting charges', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Accepted terms',
        'direction' => Direction::Payable->value,
        'amount' => '50.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $term = ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'profit',
        'basis' => 'fixed_total',
        'period' => 'monthly',
        'total_payable_minor' => 6000,
        'fixed_total_agreed_upfront_at' => now(),
        'fixed_total_agreed_upfront_by' => $owner->getKey(),
        'fixed_total_posted_at' => null,
    ]);
    $shareResult = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $hash = app(AgreementSnapshot::class)->hash(app(AgreementSnapshot::class)->forRecord($record));

    $this->post(route('shares.acknowledge', ['token' => $shareResult['token']]), [
        'name' => 'Accepted terms',
        'agreementHash' => app(AgreementSnapshot::class)->hash(app(AgreementSnapshot::class)->forRecord($record)),
    ])->assertRedirect(route('shares.show', ['token' => $shareResult['token']]));

    $term = $term->fresh();
    expect($shareResult['share']->fresh()->acknowledged_hash)->toBe($hash)
        ->and($shareResult['share']->fresh()->acknowledged_name)->toBe('Accepted terms')
        ->and($term->is_formal)->toBeFalse()
        ->and($term->mode)->toBe('auto_propose')
        ->and($term->fixed_total_posted_at)->toBeNull()
        ->and($obligation->moneyMovements()->count())->toBe(1);
    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::now($profile->timezone));
    expect($obligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->where('status', MovementStatus::Confirmed->value)->exists())->toBeFalse();

    $this->get(route('shares.show', ['token' => $shareResult['token']]))
        ->assertOk()
        ->assertDontSee('Acknowledge this promise')
        ->assertSee('Acknowledged by Accepted terms');
});

test('acceptance refuses a stale versioned terms hash', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Changed terms',
        'direction' => Direction::Payable->value,
        'amount' => '15.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $term = ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'manual',
        'kind' => 'profit',
        'rate' => '0.03000000',
        'basis' => 'principal',
        'period' => 'monthly',
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $oldHash = app(AgreementSnapshot::class)->hash(app(AgreementSnapshot::class)->forRecord($record));
    $term->forceFill(['rate' => '0.04000000'])->save();

    expect(fn () => app(AcknowledgeShare::class)->handle(
        $share['share'],
        AcknowledgeShareData::fromInput([
            'name' => 'Sam',
            'agreementHash' => $oldHash,
        ]),
    ))->toThrow(ValidationException::class);
    expect($share['share']->fresh()->acknowledged_at)->toBeNull();
});

test('plain acknowledgement works without charge terms and records share notifications', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Plain acknowledgement',
        'direction' => Direction::Receivable->value,
        'amount' => '25.00',
    ], 'MYR'));
    $shareResult = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));

    $this->get(route('shares.show', ['token' => $shareResult['token']]))
        ->assertSee('Acknowledge this promise')
        ->assertSee('You owe')
        ->assertDontSee('They owe you')
        ->assertSee('It does not authorize or post any charge or payment.');
    $this->post(route('shares.acknowledge', ['token' => $shareResult['token']]), ['name' => 'Plain acknowledgement', 'agreementHash' => app(AgreementSnapshot::class)->hash(app(AgreementSnapshot::class)->forRecord($record))])
        ->assertRedirect(route('shares.show', ['token' => $shareResult['token']]));

    expect($shareResult['share']->fresh()->acknowledged_name)->toBe('Plain acknowledgement')
        ->and($owner->notifications()->where('type', NotificationType::ShareAcknowledged->value)->exists())->toBeTrue();
    $this->actingAs($owner)->get(route('notifications.index'))->assertOk()->assertSee('Plain acknowledgement acknowledged a promise');
    Livewire::actingAs($owner)->test(NotificationCenter::class)->assertSee('Plain acknowledgement');
});

test('private promise sharing is limited to its creator and disputed notices respect record visibility', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $creator = User::factory()->create();
    $otherEditor = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $creator->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $otherEditor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $record = app(CreatePromise::class)->handle($creator, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Creator private',
        'direction' => Direction::Payable->value,
        'amount' => '40.00',
        'visibility' => RecordVisibility::Private->value,
    ], 'MYR'));
    ProfileMember::query()->where('profile_id', $profile->getKey())->where('user_id', $creator->getKey())
        ->update(['role' => MemberRole::Viewer->value]);
    expect(fn () => app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()])))->toThrow(AuthorizationException::class);
    expect(fn () => app(CreateRecordShare::class)->handle(
        $otherEditor,
        $record,
        CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]),
    ))->toThrow(AuthorizationException::class);
    $share = app(CreateRecordShare::class)->handle($creator, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));

    expect(fn () => app(CreateRecordShare::class)->handle(
        $viewer,
        $record,
        CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]),
    ))->toThrow(AuthorizationException::class);

    $snapshots = app(AgreementSnapshot::class);
    $this->post(route('shares.dispute', ['token' => $share['token']]), [
        'name' => 'Creator private',
        'obligationId' => $record->obligations->firstOrFail()->getKey(),
        'disputeHash' => $snapshots->obligationDisputeHash($record, (string) $record->obligations->firstOrFail()->getKey(), $snapshots->forRecord($record)),
        'aspect' => 'obligation',
        'note' => 'We disagree about the amount.',
    ])->assertRedirect(route('shares.show', ['token' => $share['token']]));

    expect($record->obligations->firstOrFail()->fresh()->status)->toBe(ObligationStatus::Disputed)
        ->and($share['share']->fresh()->disputed_obligation_id)->toBe($record->obligations->firstOrFail()->getKey())
        ->and($share['share']->fresh()->disputed_name)->toBe('Creator private')
        ->and($profile->activityEntries()->where('action', 'record_share_created')->exists())->toBeTrue()
        ->and($profile->activityEntries()->where('action', 'record_share_disputed')->exists())->toBeTrue();
    Notification::assertNotSentTo($owner, ShareDisputed::class);
    Notification::assertSentTo($creator, ShareDisputed::class);
    Notification::assertNotSentTo($otherEditor, ShareDisputed::class);
    Notification::assertNotSentTo($viewer, ShareDisputed::class);

    $this->actingAs($viewer)->get(route('promises.show', [$profile, $record]))->assertNotFound();
});

test('share revocation is activity logged and immediately disables its public token', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Revocable share',
        'direction' => Direction::Payable->value,
        'amount' => '2.00',
    ], 'MYR'));
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));

    app(RevokeRecordShare::class)->handle($owner, $share['share']);

    expect($share['share']->fresh()->revoked_at)->not->toBeNull()
        ->and($profile->activityEntries()->where('action', 'record_share_revoked')->exists())->toBeTrue();
    $this->get(route('shares.show', ['token' => $share['token']]))->assertNotFound();
});

test('revoked and expired links are not public', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Expired share',
        'direction' => Direction::Payable->value,
        'amount' => '5.00',
    ], 'MYR'));
    $expiredToken = 'expired-token';
    $expired = RecordShare::factory()->create([
        'record_id' => $record->getKey(),
        'created_by' => $owner->getKey(),
        'token_hash' => hash('sha256', $expiredToken),
        'expires_at' => now()->subMinute(),
    ]);
    $revokedToken = 'revoked-token';
    $revoked = RecordShare::factory()->create([
        'record_id' => $record->getKey(),
        'created_by' => $owner->getKey(),
        'token_hash' => hash('sha256', $revokedToken),
        'revoked_at' => now(),
    ]);

    $this->get(route('shares.show', ['token' => $expiredToken]))->assertNotFound();
    $this->get(route('shares.show', ['token' => $revokedToken]))->assertNotFound();
    expect($expired->token_hash)->not->toBe($expiredToken)
        ->and($revoked->token_hash)->not->toBe($revokedToken);
});

test('inbox supports all notification types and blocks private record notification links', function () {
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
    $private = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Hidden notification target',
        'direction' => Direction::Payable->value,
        'amount' => '7.00',
        'visibility' => RecordVisibility::Private->value,
    ], 'MYR'));
    $shared = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Visible notification target',
        'visibility' => RecordVisibility::Shared->value,
        'direction' => Direction::Payable->value,
        'amount' => '6.00',
    ], 'MYR'));
    $viewer->notify(new ShareAcknowledged([
        'profile_id' => $profile->getKey(),
        'record_id' => $private->getKey(),
        'title' => $private->title,
        'share_id' => 'share-id',
        'actor_name' => 'Counterparty',
    ]));
    $viewer->notify(new ShareDisputed([
        'profile_id' => $profile->getKey(),
        'record_id' => $shared->getKey(),
        'title' => $shared->title,
        'share_id' => 'other-share-id',
        'actor_name' => 'Counterparty',
    ]));

    $this->actingAs($viewer)->get(route('notifications.index'))
        ->assertOk()
        ->assertDontSee('Hidden notification target')
        ->assertDontSee('Counterparty acknowledged a promise')
        ->assertSee('Counterparty disputed a promise')
        ->assertSee('Visible notification target');
});

test('new share links expire after seven days by default', function () {
    $this->freezeTime();
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Expiry recipient',
        'direction' => Direction::Receivable->value,
        'amount' => '50.00',
    ], 'MYR'));

    $result = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    expect($result['share']->fresh()->expires_at->toDateTimeString())->toBe(now()->addDays(7)->toDateTimeString());
    $url = route('shares.show', ['token' => $result['token']]);
    $this->get($url)->assertOk();
    $this->travel(7)->days();
    $this->get($url)->assertNotFound();
    $this->postJson(route('shares.acknowledge', ['token' => $result['token']]), ['name' => 'Expired guest'])->assertNotFound();
    $this->postJson(route('shares.dispute', ['token' => $result['token']]), ['name' => 'Expired guest', 'obligationId' => $record->obligations->firstOrFail()->getKey()])->assertNotFound();
});

test('guest disputes affect only a selected unsettled obligation on the shared record', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Scoped dispute',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $primary = $record->obligations->firstOrFail();
    $other = app(AddObligation::class)->handle($owner, $record, AddObligationData::fromInput([
        'direction' => Direction::Payable->value,
        'amount' => '20.00',
    ], 'MYR'));
    $settled = app(AddObligation::class)->handle($owner, $record, AddObligationData::fromInput([
        'direction' => Direction::Payable->value,
        'amount' => '30.00',
    ], 'MYR'));
    $settled->forceFill(['status' => ObligationStatus::Settled])->save();
    $unrelated = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Unrelated promise',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'))->obligations->firstOrFail();
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $url = route('shares.dispute', ['token' => $share['token']]);
    $snapshots = app(AgreementSnapshot::class);
    $hash = $snapshots->obligationDisputeHash($record, (string) $other->getKey(), $snapshots->forRecord($record));

    $this->postJson($url, ['name' => 'Scoped dispute'])->assertUnprocessable();
    $this->postJson($url, ['name' => 'Scoped dispute', 'obligationId' => $other->getKey(), 'aspect' => 'obligation'])->assertUnprocessable()->assertJsonValidationErrors('disputeHash');
    $this->postJson($url, ['name' => 'Scoped dispute', 'obligationId' => $unrelated->getKey(), 'disputeHash' => $hash, 'aspect' => 'obligation'])->assertNotFound();
    $this->postJson($url, ['name' => 'Scoped dispute', 'obligationId' => $settled->getKey(), 'disputeHash' => $hash, 'aspect' => 'obligation'])->assertUnprocessable();
    $other->forceFill(['due_on' => today()->addDays(3)])->save();
    $this->postJson($url, ['name' => 'Scoped dispute', 'obligationId' => $other->getKey(), 'disputeHash' => $hash, 'aspect' => 'obligation'])->assertUnprocessable()->assertJsonValidationErrors('disputeHash');
    expect($other->fresh()->status)->toBe(ObligationStatus::Open)
        ->and($share['share']->fresh()->disputed_at)->toBeNull();
    $hash = $snapshots->obligationDisputeHash($record, (string) $other->getKey(), $snapshots->forRecord($record));
    $this->post($url, ['name' => 'Scoped dispute', 'obligationId' => $other->getKey(), 'disputeHash' => $hash, 'aspect' => 'obligation'])->assertRedirect();
    $this->postJson($url, ['name' => 'Scoped dispute', 'obligationId' => $primary->getKey(), 'disputeHash' => $hash, 'aspect' => 'obligation'])->assertUnprocessable();

    expect($primary->fresh()->status)->toBe(ObligationStatus::Open)
        ->and($other->fresh()->status)->toBe(ObligationStatus::Disputed)
        ->and($settled->fresh()->status)->toBe(ObligationStatus::Settled)
        ->and($unrelated->fresh()->status)->toBe(ObligationStatus::Open)
        ->and($share['share']->fresh()->disputed_obligation_id)->toBe($other->getKey());
});

test('agreement acknowledgements are single-use snapshots and due date changes require a new review', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Snapshot person',
        'direction' => Direction::Payable->value,
        'amount' => '60.00',
        'dueOn' => today()->addDay()->toDateString(),
    ], 'MYR'));
    $snapshots = app(AgreementSnapshot::class);
    $original = $snapshots->forRecord($record);
    $hash = $snapshots->hash($original);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $url = route('shares.acknowledge', ['token' => $share['token']]);
    $obligation = $record->obligations->firstOrFail();
    $obligation->forceFill(['due_on' => today()->addDays(2)])->save();
    $this->postJson($url, ['name' => 'Snapshot person', 'agreementHash' => $hash])->assertUnprocessable();
    $newHash = $snapshots->hash($snapshots->forRecord($record));
    $this->post($url, ['name' => 'Snapshot person', 'agreementHash' => $newHash])->assertRedirect();
    $accepted = $share['share']->fresh();
    expect($accepted->acknowledged_hash)->toBe($newHash)
        ->and($snapshots->hash($accepted->acknowledged_snapshot))->toBe($newHash);
    $this->postJson($url, ['name' => 'Other guest', 'agreementHash' => $newHash])->assertUnprocessable();
    $obligation->forceFill(['due_on' => today()->addDays(3)])->save();
    $this->get(route('shares.show', ['token' => $share['token']]))->assertSee('The agreement has changed since this link was acknowledged')->assertDontSee('Acknowledged by Snapshot person');
    expect($share['share']->fresh()->acknowledged_hash)->toBe($newHash);
});

test('public share describes reverse settlements as net settled and preserves the current balance direction', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $date = today($profile->timezone)->toDateString();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Refund due to counterparty',
        'direction' => Direction::Receivable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $writer = app(RecordMoneyMovement::class);
    $writer->handle($owner, $obligation, RecordMovementData::confirmed(12500, 'MYR', MoneyEntry::Collection, $date, allowOverpayment: true));
    $writer->handle($owner, $obligation, RecordMovementData::settlement(500, 'MYR', $date));
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));

    $this->get(route('shares.show', ['token' => $share['token'], 'lang' => 'en']))
        ->assertOk()
        ->assertSee('owes you')
        ->assertSee('Net settled')
        ->assertSee(Money::display(12000, 'MYR'))
        ->assertSee(Money::display(2000, 'MYR'));

    $this->get(route('shares.show', ['token' => $share['token'], 'lang' => 'ms']))
        ->assertOk()
        ->assertSee('Penyelesaian bersih');
});

test('guest dispute state changes after a partial settlement without changing accepted agreement identity', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Dispute balance changed',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $snapshots = app(AgreementSnapshot::class);
    $agreement = $snapshots->forRecord($record);
    $agreementHash = $snapshots->hash($agreement);
    $disputeHash = $snapshots->obligationDisputeHash($record, (string) $obligation->getKey(), $agreement);
    app(AcknowledgeShare::class)->handle($share['share'], AcknowledgeShareData::fromInput([
        'name' => 'Dispute balance changed',
        'agreementHash' => $agreementHash,
    ]));
    app(RecordMoneyMovement::class)->handle($owner, $obligation, RecordMovementData::settlement(1000, 'MYR', today($profile->timezone)->toDateString()));
    $current = $snapshots->forRecord($record);

    expect($snapshots->hash($current))->toBe($agreementHash)
        ->and($snapshots->obligationDisputeHash($record, (string) $obligation->getKey(), $current))->not->toBe($disputeHash);
    $url = route('shares.dispute', ['token' => $share['token']]);
    $input = ['name' => 'Dispute balance changed', 'obligationId' => $obligation->getKey(), 'disputeHash' => $disputeHash, 'aspect' => 'obligation'];
    $this->postJson($url, $input)->assertUnprocessable()->assertJsonValidationErrors('disputeHash');
    expect($obligation->fresh()->status)->toBe(ObligationStatus::Open)
        ->and($share['share']->fresh()->disputed_at)->toBeNull();
    $this->post($url, array_replace($input, ['disputeHash' => $snapshots->obligationDisputeHash($record, (string) $obligation->getKey(), $current)]))->assertRedirect();
    expect($obligation->fresh()->status)->toBe(ObligationStatus::Disputed)
        ->and($share['share']->fresh()->acknowledged_hash)->toBe($agreementHash);
});

test('share lifetimes cannot exceed the bounded expiry window or issue expired links', function () {
    $this->travelTo(now()->startOfSecond());
    expect(fn () => CreateRecordShareData::fromInput(['expiresAt' => now()->addDays(31)->toIso8601String(), 'recipientPartyId' => '00000000-0000-0000-0000-000000000001']))->toThrow(ValidationException::class);
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Bounded share',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $data = CreateRecordShareData::fromInput(['expiresAt' => now()->addMinute()->toIso8601String(), 'recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]);
    $this->travel(2)->minutes();
    expect(fn () => app(CreateRecordShare::class)->handle($owner, $record, $data))->toThrow(ValidationException::class)
        ->and($record->shares()->count())->toBe(0);
});

test('local midnight changes instalment presentation without invalidating a reviewed dispute', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-10 23:59:00', 'Asia/Kuala_Lumpur'));
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $profile->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Midnight dispute',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->instalments()->create([
        'sequence' => 1,
        'due_on' => today($profile->timezone)->toDateString(),
        'amount_minor' => 10000,
        'currency' => 'MYR',
        'paid_minor' => 0,
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $view = app(RecordShareView::class);
    $before = $view->forShare($share['share']);
    expect($before['instalments'][0]['status'])->toBe(InstalmentStatus::Pending->value);

    $this->travel(2)->minutes();
    $after = $view->forShare($share['share']->fresh());
    expect($after['instalments'][0]['status'])->toBe(InstalmentStatus::Overdue->value)
        ->and($after['agreement_hash'])->toBe($before['agreement_hash'])
        ->and($after['dispute_options'][0]['dispute_hash'])->toBe($before['dispute_options'][0]['dispute_hash']);

    $this->post(route('shares.dispute', ['token' => $share['token']]), [
        'name' => 'Midnight dispute',
        'obligationId' => $obligation->getKey(),
        'aspect' => 'obligation',
        'disputeHash' => $before['dispute_options'][0]['dispute_hash'],
    ])->assertRedirect();
    expect($obligation->fresh()->status)->toBe(ObligationStatus::Disputed)
        ->and($share['share']->fresh()->disputed_obligation_id)->toBe($obligation->getKey());
});

test('actual instalment progress still invalidates the previous dispute revision', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Instalment dispute progress',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->instalments()->create([
        'sequence' => 1,
        'due_on' => today($profile->timezone)->addDay()->toDateString(),
        'amount_minor' => 10000,
        'currency' => 'MYR',
        'paid_minor' => 0,
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $view = app(RecordShareView::class);
    $before = $view->forShare($share['share']);
    app(RecordMoneyMovement::class)->handle($owner, $obligation, RecordMovementData::settlement(1000, 'MYR', today($profile->timezone)->toDateString()));
    $after = $view->forShare($share['share']->fresh());
    expect($after['instalments'][0]['paid_minor'])->toBe(1000)
        ->and($after['agreement_hash'])->toBe($before['agreement_hash'])
        ->and($after['dispute_options'][0]['dispute_hash'])->not->toBe($before['dispute_options'][0]['dispute_hash']);

    $this->postJson(route('shares.dispute', ['token' => $share['token']]), [
        'name' => 'Instalment dispute progress',
        'obligationId' => $obligation->getKey(),
        'aspect' => 'obligation',
        'disputeHash' => $before['dispute_options'][0]['dispute_hash'],
    ])->assertUnprocessable()->assertJsonValidationErrors('disputeHash');
    expect($share['share']->fresh()->disputed_at)->toBeNull();
});

test('public share rate labels are localized without exposing record social preview metadata', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Localized rate',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'manual',
        'kind' => 'interest',
        'basis' => 'flat',
        'rate' => '0.01000000',
        'period' => 'monthly',
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));

    $this->get(route('shares.show', ['token' => $share['token'], 'lang' => 'en']))
        ->assertOk()
        ->assertSee('0.01000000 per monthly')
        ->assertDontSee('property="og:', false);
    $this->get(route('shares.show', ['token' => $share['token'], 'lang' => 'ms']))
        ->assertOk()
        ->assertSee('0.01000000 setiap bulanan')
        ->assertDontSee('0.01000000 per')
        ->assertDontSee('property="og:', false);

    $obligation->chargeTerms()->update(['period' => null]);
    $this->get(route('shares.show', ['token' => $share['token'], 'lang' => 'ms']))
        ->assertOk()
        ->assertSee('Kadar: 0.01000000')
        ->assertDontSee('share.charge_periods.');
});
