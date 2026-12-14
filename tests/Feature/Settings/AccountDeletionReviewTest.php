<?php

use App\Features\PromiseTracker\Actions\Auth\RequestAccountDeletionReview;
use App\Features\PromiseTracker\Actions\Staff\ReviewAccountDeletion;
use App\Features\PromiseTracker\Actions\Staff\RevokeStaffRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Models\AccountDeletionReview;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\SupportAuditEntry;
use App\Features\PromiseTracker\Models\User;
use Database\Seeders\StaffRolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('blocked account requests a private staff review only after password confirmation', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $record = Record::factory()->create([
        'profile_id' => $user->financialProfiles()->firstOrFail()->getKey(),
        'created_by' => $other->getKey(),
        'visibility' => RecordVisibility::Private,
        'title' => 'Another person private title',
    ]);

    Livewire::actingAs($user)->test('pages::settings.delete-user-modal')
        ->call('reviewDeletion')
        ->set('password', 'wrong-password')
        ->call('requestReview')
        ->assertHasErrors('password');

    expect(AccountDeletionReview::query()->count())->toBe(0);

    Livewire::actingAs($user)->test('pages::settings.delete-user-modal')
        ->call('reviewDeletion')
        ->set('password', 'password')
        ->call('requestReview')
        ->assertHasNoErrors()
        ->assertSee(__('app.account_deletion_review_pending'))
        ->assertDontSee($record->title)
        ->assertSet('password', '');

    $review = AccountDeletionReview::query()->sole();
    expect($review->user_id)->toBe($user->getKey())
        ->and($review->blockers)->toBe(['app.account_deletion_workspace_review'])
        ->and(app(RequestAccountDeletionReview::class)->handle($user)->getKey())->toBe($review->getKey());

    Livewire::actingAs($other)->test('pages::settings.delete-user-modal')
        ->assertDontSee(__('app.account_deletion_review_pending'))
        ->set('password', 'password')
        ->call('cancelReview')
        ->assertHasNoErrors();

    expect($review->fresh())->not->toBeNull();

    Livewire::actingAs($user)->test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('cancelReview')
        ->assertHasNoErrors();

    expect($review->fresh())->toBeNull()
        ->and($record->fresh())->not->toBeNull();
});

test('only a distinct authorized lead can review and the review never overrides blockers', function () {
    $this->seed(StaffRolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $agent = User::factory()->create();
    $lead = User::factory()->create();
    $user->assignRole('support_lead');
    $agent->assignRole('support_agent');
    $lead->assignRole('support_lead');
    $record = Record::factory()->create([
        'profile_id' => $user->financialProfiles()->firstOrFail()->getKey(),
        'created_by' => $user->getKey(),
        'visibility' => RecordVisibility::Shared,
    ]);

    $review = app(RequestAccountDeletionReview::class)->handle($user);
    expect(fn () => app(ReviewAccountDeletion::class)->handle($agent, $review))->toThrow(AuthorizationException::class);
    expect(fn () => app(ReviewAccountDeletion::class)->handle($user, $review))->toThrow(AuthorizationException::class);

    $review = app(ReviewAccountDeletion::class)->handle($lead, $review);
    expect($review->reviewed_at)->not->toBeNull()
        ->and($review->blockers)->toBe(['app.account_deletion_staff_review', 'app.account_deletion_workspace_review']);
    expect(fn () => app(ReviewAccountDeletion::class)->handle($lead, $review))->toThrow(AuthorizationException::class);

    $entry = SupportAuditEntry::query()->where('action', 'account_deletion.reviewed')->sole();
    expect($entry->actor_id)->toBe($lead->getKey())
        ->and($entry->subject_id)->toBe($review->getKey())
        ->and($entry->profile_id)->toBeNull()
        ->and($entry->metadata)->toBe(['count' => 2, 'status' => 'blocked']);

    Livewire::actingAs($user)->test('pages::settings.delete-user-modal')
        ->assertSee(__('app.account_deletion_review_returned'))
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors('account');

    expect($record->fresh())->not->toBeNull()
        ->and($user->fresh())->not->toBeNull();
});

test('review without blockers is unnecessary and review records never prevent eligible deletion', function () {
    $user = User::factory()->create();
    expect(fn () => app(RequestAccountDeletionReview::class)->handle($user))->toThrow(ValidationException::class);
    $record = Record::factory()->create([
        'profile_id' => $user->financialProfiles()->firstOrFail()->getKey(),
        'created_by' => $user->getKey(),
        'visibility' => RecordVisibility::Shared,
    ]);
    $review = app(RequestAccountDeletionReview::class)->handle($user);
    $record->delete();

    Livewire::actingAs($user)->test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasNoErrors()
        ->assertRedirect('/');

    expect($user->fresh())->toBeNull()->and($review->fresh())->toBeNull();
});

test('account deletion purges only the deleting users database sessions', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    foreach ([$user, $other] as $owner) {
        DB::table('sessions')->insert([
            'id' => (string) $owner->getKey(),
            'user_id' => $owner->getKey(),
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);
    }

    Livewire::actingAs($user)->test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasNoErrors();

    $this->assertDatabaseMissing('sessions', ['user_id' => $user->getKey()]);
    $this->assertDatabaseHas('sessions', ['user_id' => $other->getKey()]);
});

test('a revoked support lead cannot review an account deletion using stale permissions', function () {
    $this->seed(StaffRolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $lead = User::factory()->create();
    $security = User::factory()->create();
    $lead->assignRole('support_lead');
    $security->assignRole('security_admin');
    Record::factory()->create([
        'profile_id' => $user->financialProfiles()->firstOrFail()->getKey(),
        'created_by' => $user->getKey(),
        'visibility' => RecordVisibility::Shared,
    ]);
    $review = app(RequestAccountDeletionReview::class)->handle($user);
    expect($lead->can('accountDeletionReview.review'))->toBeTrue();

    app(RevokeStaffRole::class)->handle($security, $lead, 'support_lead');

    expect(fn () => app(ReviewAccountDeletion::class)->handle($lead, $review))->toThrow(AuthorizationException::class)
        ->and($review->fresh()->reviewed_at)->toBeNull()
        ->and(SupportAuditEntry::query()->where('actor_id', $lead->getKey())->count())->toBe(0);
});
