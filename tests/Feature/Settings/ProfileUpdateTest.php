<?php

use App\Features\PromiseTracker\Actions\Profiles\SetNotificationPreference;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PaymentDestination;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\SupportAccessGrant;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('profile page is displayed', function () {
    $this->actingAs($user = User::factory()->create());

    $this->get(route('profile.edit'))->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', 'test@example.com')
        ->call('updateProfileInformation');

    $response->assertHasNoErrors();

    $user->refresh();

    expect($user->name)->toEqual('Test User')
        ->and($user->email)->toEqual('test@example.com')
        ->and($user->email_verified_at)->toBeNull();
});

test('email verification status is unchanged when email address is unchanged', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', $user->email)
        ->call('updateProfileInformation');

    $response->assertHasNoErrors();

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('user can delete their account', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    app(SetNotificationPreference::class)->handle($user, NotificationType::ReminderDue, false);
    app(SetNotificationPreference::class)->handle($other, NotificationType::ReminderDue, false);

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser');

    $response
        ->assertHasNoErrors()
        ->assertRedirect('/');

    expect($user->fresh())->toBeNull()
        ->and(auth()->check())->toBeFalse()
        ->and($user->notificationPreferences()->count())->toBe(0)
        ->and($other->notificationPreferences()->count())->toBe(2);
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'wrong-password')
        ->call('deleteUser');

    $response->assertHasErrors(['password']);

    expect($user->fresh())->not->toBeNull();
});

test('account deletion cannot orphan a private record in another workspace', function () {
    $user = User::factory()->create();
    $owner = User::factory()->create();
    $record = Record::factory()->create([
        'profile_id' => $owner->financialProfiles()->firstOrFail()->getKey(),
        'created_by' => $user->getKey(),
        'visibility' => RecordVisibility::Private,
    ]);

    $this->actingAs($user);
    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account']);

    expect($user->fresh())->not->toBeNull()
        ->and($record->fresh()->created_by)->toBe($user->getKey())
        ->and($record->fresh()->visibility)->toBe(RecordVisibility::Private)
        ->and(auth()->check())->toBeTrue();
});

test('account deletion cannot cascade a workspace ledger belonging to another creator', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = Record::factory()->create([
        'profile_id' => $profile->getKey(),
        'created_by' => $member->getKey(),
        'visibility' => RecordVisibility::Private,
    ]);

    $this->actingAs($owner);
    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account']);

    expect($owner->fresh())->not->toBeNull()
        ->and($profile->fresh())->not->toBeNull()
        ->and($record->fresh()->created_by)->toBe($member->getKey());
});

test('account deletion cannot cascade shared ledger history', function () {
    $user = User::factory()->create();
    $record = Record::factory()->create([
        'profile_id' => $user->financialProfiles()->firstOrFail()->getKey(),
        'created_by' => $user->getKey(),
        'visibility' => RecordVisibility::Shared,
    ]);

    $this->actingAs($user);
    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account']);

    expect($user->fresh())->not->toBeNull()
        ->and($record->fresh())->not->toBeNull();
});

test('account deletion blocks retained external movement attribution before foreign key failure', function () {
    $user = User::factory()->create();
    $owner = User::factory()->create();
    $record = Record::factory()->create([
        'profile_id' => $owner->financialProfiles()->firstOrFail()->getKey(),
        'created_by' => $owner->getKey(),
        'visibility' => RecordVisibility::Shared,
    ]);
    $obligation = Obligation::factory()->for($record)->create();
    $movement = MoneyMovement::factory()->for($obligation)->create(['recorded_by' => $user->getKey()]);

    $this->actingAs($user);
    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account'])
        ->assertSee(__('app.account_deletion_history_review'));

    expect($user->fresh())->not->toBeNull()
        ->and($movement->fresh()->recorded_by)->toBe($user->getKey());
});

test('account deletion blocks private stored evidence instead of orphaning its file', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $user->getKey(), 'visibility' => RecordVisibility::Private]);
    $attachment = Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_id' => $record->getKey(),
        'recorded_by' => $user->getKey(),
        'disk_path' => 'attachments/private-file.pdf',
        'link_url' => null,
    ]);

    $this->actingAs($user);
    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account'])
        ->assertSee(__('app.account_deletion_evidence_review'));

    expect($user->fresh())->not->toBeNull()
        ->and($attachment->fresh())->not->toBeNull();
});

test('account deletion preserves fixed-total attestation in another workspace', function () {
    $user = User::factory()->create();
    $owner = User::factory()->create();
    $record = Record::factory()->create([
        'profile_id' => $owner->financialProfiles()->firstOrFail()->getKey(),
        'created_by' => $owner->getKey(),
        'visibility' => RecordVisibility::Shared,
    ]);
    $obligation = Obligation::factory()->for($record)->create();
    $terms = ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'basis' => 'fixed_total',
        'total_payable_minor' => 15000,
        'fixed_total_agreed_upfront_at' => now(),
        'fixed_total_agreed_upfront_by' => $user->getKey(),
        'terms_hash' => str_repeat('a', 64),
    ]);

    $this->actingAs($user);
    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account'])
        ->assertSee(__('app.account_deletion_history_review'));

    expect($user->fresh())->not->toBeNull()
        ->and($terms->fresh()->fixed_total_agreed_upfront_by)->toBe($user->getKey())
        ->and($terms->fresh()->fixed_total_agreed_upfront_at)->not->toBeNull()
        ->and(auth()->check())->toBeTrue();
});

test('account deletion preserves external payment destination verification attribution', function () {
    $user = User::factory()->create();
    $owner = User::factory()->create();
    $party = Party::factory()->create(['profile_id' => $owner->financialProfiles()->firstOrFail()->getKey()]);
    $destination = PaymentDestination::factory()->for($party)->create([
        'created_by' => $owner->getKey(),
        'is_verified' => true,
        'verified_by' => $user->getKey(),
        'verified_at' => now(),
    ]);

    $this->actingAs($user);
    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account'])
        ->assertSee(__('app.account_deletion_history_review'));

    expect($destination->fresh()->verified_by)->toBe($user->getKey())
        ->and($user->fresh())->not->toBeNull();
});

test('account deletion preserves support history attribution', function (string $field) {
    $user = User::factory()->create();
    $owner = User::factory()->create();
    $case = SupportCase::factory()->create([
        'profile_id' => $owner->financialProfiles()->firstOrFail()->getKey(),
        'opened_by' => $owner->getKey(),
    ]);
    $subject = $field === 'closed_by'
        ? tap($case, fn (SupportCase $case) => $case->update(['closed_by' => $user->getKey(), 'closed_at' => now()]))
        : SupportAccessGrant::factory()->create(['case_id' => $case->getKey(), 'requested_by' => $owner->getKey(), $field => $user->getKey()]);

    $this->actingAs($user);
    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account'])
        ->assertSee(__('app.account_deletion_support_review'));

    expect($subject->fresh()->getAttribute($field))->toBe($user->getKey())
        ->and($user->fresh())->not->toBeNull();
})->with(['closed_by', 'approved_by', 'revoked_by']);

test('account deletion readiness reports all blockers without deleting or exposing foreign record details', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $private = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $user->getKey(), 'visibility' => RecordVisibility::Private]);
    Attachment::factory()->create([
        'profile_id' => $profile->getKey(), 'attachable_id' => $private->getKey(), 'recorded_by' => $user->getKey(),
        'disk_path' => 'attachments/private-review.pdf', 'link_url' => null,
    ]);
    $external = Record::factory()->create([
        'profile_id' => $other->financialProfiles()->firstOrFail()->getKey(), 'created_by' => $other->getKey(),
        'title' => 'Other account secret', 'visibility' => RecordVisibility::Private,
    ]);
    MoneyMovement::factory()->for(Obligation::factory()->for($external)->create())->create(['recorded_by' => $user->getKey()]);
    $shared = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $user->getKey(), 'visibility' => RecordVisibility::Shared]);

    Livewire::actingAs($user)->test('pages::settings.delete-user-modal')
        ->call('reviewDeletion')
        ->assertSet('reviewed', true)
        ->assertSee(__('app.account_deletion_evidence_review'))
        ->assertSee(__('app.account_deletion_history_review'))
        ->assertSee(__('app.account_deletion_workspace_review'))
        ->assertDontSee('Other account secret')
        ->assertHasNoErrors();

    expect($user->fresh())->not->toBeNull()->and($shared->fresh())->not->toBeNull();
});

test('account deletion preserves another contributor movement in an owned private record', function () {
    $owner = User::factory()->create();
    $contributor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = Record::factory()->create([
        'profile_id' => $profile->getKey(),
        'created_by' => $owner->getKey(),
        'visibility' => RecordVisibility::Private,
    ]);
    $movement = MoneyMovement::factory()->for(Obligation::factory()->for($record)->create())->create(['recorded_by' => $contributor->getKey()]);

    Livewire::actingAs($owner)->test('pages::settings.delete-user-modal')
        ->call('reviewDeletion')
        ->assertSee(__('app.account_deletion_history_review'))
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account']);

    expect($owner->fresh())->not->toBeNull()
        ->and($record->fresh())->not->toBeNull()
        ->and($movement->fresh()->recorded_by)->toBe($contributor->getKey());
});

test('reviewed account deletion schedules only the owners private evidence for durable disposal', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'visibility' => RecordVisibility::Private]);
    $path = 'attachments/owned-private.pdf';
    Storage::disk('private')->put($path, 'private evidence');
    $attachment = Attachment::factory()->create([
        'profile_id' => $profile->getKey(), 'attachable_id' => $record->getKey(), 'recorded_by' => $owner->getKey(),
        'disk_path' => $path, 'link_url' => null,
    ]);

    Livewire::actingAs($owner)->test('pages::settings.delete-user-modal')
        ->set('disposeOwnedEvidence', true)
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account']);

    $this->assertDatabaseMissing('evidence_disposals', ['disk_path' => $path]);

    Livewire::actingAs($owner)->test('pages::settings.delete-user-modal')
        ->call('reviewDeletion')
        ->assertSee(__('app.account_deletion_evidence_consent'))
        ->set('disposeOwnedEvidence', true)
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasNoErrors()
        ->assertRedirect('/');

    expect($owner->fresh())->toBeNull()
        ->and($attachment->fresh())->toBeNull();
    $this->assertDatabaseHas('evidence_disposals', ['disk_path' => $path]);
    Storage::disk('private')->assertExists($path);
});

test('private evidence disposal consent never overrides another contributors history', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'visibility' => RecordVisibility::Private]);
    $path = 'attachments/other-contributor.pdf';
    Storage::disk('private')->put($path, 'another persons evidence');
    $attachment = Attachment::factory()->create([
        'profile_id' => $profile->getKey(), 'attachable_id' => $record->getKey(), 'recorded_by' => $other->getKey(),
        'disk_path' => $path, 'link_url' => null,
    ]);

    Livewire::actingAs($owner)->test('pages::settings.delete-user-modal')
        ->call('reviewDeletion')
        ->set('disposeOwnedEvidence', true)
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['account'])
        ->assertSee(__('app.account_deletion_history_review'));

    expect($owner->fresh())->not->toBeNull()
        ->and($attachment->fresh())->not->toBeNull();
    $this->assertDatabaseMissing('evidence_disposals', ['disk_path' => $path]);
    Storage::disk('private')->assertExists($path);
});
