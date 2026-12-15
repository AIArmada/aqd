<?php

use App\Features\PromiseTracker\Actions\Auth\DeleteUserAccount;
use App\Features\PromiseTracker\Actions\Data\AcknowledgeShareData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\AcknowledgeShare;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\SupportAccessGrantStatus;
use App\Features\PromiseTracker\Domain\Enums\SupportCaseStatus;
use App\Features\PromiseTracker\Domain\Queries\AccountDeletionReadiness;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Models\ActivityEntry;
use App\Features\PromiseTracker\Models\ApiToken;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\ProfileInvite;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\SupportAccessGrant;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('explicitly reviewed deletion removes the account and credentials while preserving historical shared attribution', function () {
    $user = User::factory()->create(['name' => 'Retiring member']);
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::factory()->create([
        'profile_id' => $profile->getKey(),
        'user_id' => $user->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Retained financial facts',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'visibility' => RecordVisibility::Shared->value,
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $movement = app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement(2500, 'MYR', today($profile->timezone)->toDateString()));
    $share = app(CreateRecordShare::class)->handle($user, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $snapshot = app(AgreementSnapshot::class);
    $acknowledged = app(AcknowledgeShare::class)->handle($share['share'], AcknowledgeShareData::fromInput([
        'name' => 'Retained financial facts',
        'agreementHash' => $snapshot->hash($snapshot->forRecord($record)),
    ]));
    $evidence = Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_id' => $record->getKey(),
        'recorded_by' => $user->getKey(),
    ]);
    $invite = ProfileInvite::factory()->create(['profile_id' => $profile->getKey(), 'invited_by' => $user->getKey()]);
    $token = ApiToken::factory()->create(['profile_id' => $profile->getKey(), 'user_id' => $user->getKey()]);
    $case = SupportCase::factory()->create([
        'profile_id' => $profile->getKey(),
        'opened_by' => $user->getKey(),
        'closed_by' => $user->getKey(),
        'status' => SupportCaseStatus::Closed,
        'closed_at' => now(),
    ]);
    $grant = SupportAccessGrant::factory()->create([
        'case_id' => $case->getKey(),
        'requested_by' => $user->getKey(),
        'approved_by' => $owner->getKey(),
        'revoked_by' => $user->getKey(),
        'status' => SupportAccessGrantStatus::Revoked,
        'revoked_at' => now(),
    ]);
    $audit = app(SupportAuditLogger::class)->record($user, 'support_case.closed', $case, $profile, $case);
    $actorId = $user->getKey();
    $email = $user->email;

    Livewire::actingAs($user)->test('pages::settings.delete-user-modal')
        ->set('retainHistoricalAttribution', true)
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors('account')
        ->assertSet('retainHistoricalAttribution', false);

    Livewire::actingAs($user)->test('pages::settings.delete-user-modal')
        ->call('reviewDeletion')
        ->assertSet('canRetainHistoricalAttribution', true)
        ->assertSee(__('app.account_deletion_retained_history_consent'))
        ->set('retainHistoricalAttribution', true)
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasNoErrors()
        ->assertRedirect('/');

    expect($user->fresh())->toBeNull()
        ->and($member->fresh())->toBeNull()
        ->and($token->fresh())->toBeNull()
        ->and($record->refresh()->created_by)->toBe($actorId)
        ->and($record->creator)->toBeNull()
        ->and($movement->refresh()->recorded_by)->toBe($actorId)
        ->and($movement->amount_minor)->toBe(2500)
        ->and($evidence->refresh()->recorded_by)->toBe($actorId)
        ->and($invite->refresh()->invited_by)->toBe($actorId)
        ->and($invite->revoked_at)->not->toBeNull()
        ->and($share['share']->refresh()->created_by)->toBe($actorId)
        ->and($share['share']->revoked_at)->not->toBeNull()
        ->and($share['share']->acknowledged_hash)->toBe($acknowledged->acknowledged_hash)
        ->and($share['share']->acknowledged_snapshot)->toBe($acknowledged->acknowledged_snapshot)
        ->and($case->refresh()->closed_by)->toBe($actorId)
        ->and($grant->refresh()->revoked_by)->toBe($actorId)
        ->and($audit->refresh()->actor_id)->toBe($actorId)
        ->and($audit->actor)->toBeNull()
        ->and(ActivityEntry::query()->where('profile_id', $profile->getKey())->where('actor_user_id', $actorId)->exists())->toBeTrue()
        ->and(fn () => app(SupportAuditLogger::class)->record($user, 'stale_actor'))->toThrow(ModelNotFoundException::class);

    $this->get(route('shares.show', ['token' => $share['token']]))->assertNotFound();
    $this->actingAs($owner)->get(route('promises.show', [$profile, $record]))->assertOk()
        ->assertSee(__('app.deleted_account'));

    $replacement = User::factory()->create(['email' => $email]);
    expect($replacement->getKey())->not->toBe($actorId);
    $this->actingAs($replacement)->get(route('promises.show', [$profile, $record]))->assertNotFound();
});

test('retention consent cannot override private ownership or live support access', function () {
    $user = User::factory()->create();
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = Record::factory()->create([
        'profile_id' => $profile->getKey(),
        'created_by' => $user->getKey(),
        'visibility' => RecordVisibility::Private,
    ]);
    $case = SupportCase::factory()->create(['profile_id' => $profile->getKey(), 'opened_by' => $owner->getKey()]);
    $grant = SupportAccessGrant::factory()->create(['case_id' => $case->getKey(), 'requested_by' => $user->getKey()]);

    expect(app(AccountDeletionReadiness::class)->blockers($user, retainHistoricalAttribution: true))
        ->toContain('app.account_deletion_workspace_review', 'app.account_deletion_support_review')
        ->and(fn () => app(DeleteUserAccount::class)->handle($user, retainHistoricalAttribution: true))->toThrow(ValidationException::class)
        ->and($user->fresh())->not->toBeNull()
        ->and($record->fresh())->not->toBeNull()
        ->and($grant->refresh()->status)->toBe(SupportAccessGrantStatus::Pending);
});

test('retention consent cannot destroy another participant history in an owned workspace', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = Record::factory()->create([
        'profile_id' => $profile->getKey(),
        'created_by' => $user->getKey(),
        'visibility' => RecordVisibility::Shared,
    ]);

    expect(fn () => app(DeleteUserAccount::class)->handle($user, retainHistoricalAttribution: true))->toThrow(ValidationException::class)
        ->and($user->fresh())->not->toBeNull()
        ->and($profile->fresh())->not->toBeNull()
        ->and($record->fresh())->not->toBeNull();
});

test('closed-case requests and expired grants are retained history rather than live deletion blockers', function () {
    $user = User::factory()->create();
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $closedCase = SupportCase::factory()->create([
        'profile_id' => $profile->getKey(),
        'opened_by' => $owner->getKey(),
        'closed_by' => $owner->getKey(),
        'status' => SupportCaseStatus::Closed,
        'closed_at' => now(),
    ]);
    $closedRequest = SupportAccessGrant::factory()->create([
        'case_id' => $closedCase->getKey(),
        'requested_by' => $user->getKey(),
    ]);
    $openCase = SupportCase::factory()->create(['profile_id' => $profile->getKey(), 'opened_by' => $owner->getKey()]);
    $expiredGrant = SupportAccessGrant::factory()->create([
        'case_id' => $openCase->getKey(),
        'requested_by' => $user->getKey(),
        'approved_by' => $owner->getKey(),
        'status' => SupportAccessGrantStatus::Approved,
        'starts_at' => now()->subHours(2),
        'expires_at' => now()->subHour(),
    ]);

    expect($closedRequest->isActive())->toBeFalse()
        ->and($expiredGrant->isActive())->toBeFalse()
        ->and(app(AccountDeletionReadiness::class)->blockers($user))->toContain('app.account_deletion_support_review')
        ->and(app(AccountDeletionReadiness::class)->blockers($user, retainHistoricalAttribution: true))->toBe([]);

    app(DeleteUserAccount::class)->handle($user, retainHistoricalAttribution: true);

    expect($user->fresh())->toBeNull()
        ->and($closedRequest->refresh()->requested_by)->toBe($user->getKey())
        ->and($closedRequest->isActive())->toBeFalse()
        ->and($expiredGrant->refresh()->requested_by)->toBe($user->getKey())
        ->and($expiredGrant->isActive())->toBeFalse();
});
