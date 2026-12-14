<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\RecordAttentionQuery;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Create;
use App\Features\PromiseTracker\EntryPoints\Livewire\Today\Index;
use App\Features\PromiseTracker\Models\ImportBatch;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('today dashboard shows scoped attention items and masks balances until requested', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $otherUser = User::factory()->create();
    $otherProfile = $otherUser->financialProfiles()->firstOrFail();

    app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Visible overdue',
        'direction' => Direction::Payable->value,
        'amount' => '123.45',
        'dueOn' => today()->subDays(2)->toDateString(),
    ], 'MYR'));
    app(CreatePromise::class)->handle($otherUser, $otherProfile, CreatePromiseData::fromInput([
        'partyName' => 'Other profile hidden',
        'direction' => Direction::Payable->value,
        'amount' => '567.89',
        'dueOn' => today()->subDays(2)->toDateString(),
    ], 'MYR'));

    $this->actingAs($user)->get(route('today.index', $otherProfile))->assertNotFound();

    $component = Livewire::actingAs($user)->test(Index::class, ['profile' => $profile])
        ->assertSee(__('today.title'))
        ->assertSee('Visible overdue')
        ->assertDontSee('Other profile hidden')
        ->assertDontSee(Money::display(12345, 'MYR'));

    $component->set('showBalances', true)
        ->assertSee(Money::display(12345, 'MYR'))
        ->assertDontSee(Money::display(56789, 'MYR'))
        ->set('showBalances', false)
        ->assertDontSee(Money::display(12345, 'MYR'));
});

test('goal shortcuts select the subject and direction without putting private details in URLs', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    Livewire::withQueryParams(['direction' => 'receivable', 'subjectType' => 'quantity', 'partyName' => 'Ignored', 'note' => 'Ignored'])
        ->actingAs($user)
        ->test(Create::class, ['profile' => $profile])
        ->assertSet('direction', Direction::Receivable->value)
        ->assertSet('subjectType', SubjectType::Quantity)
        ->assertSet('visibility', RecordVisibility::Private)
        ->assertSet('partyName', '')
        ->assertSet('note', '');
});

test('unfinished capture is private to the signed-in user and profile and only resumes explicitly', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $otherUser = User::factory()->create();
    $otherProfile = $otherUser->financialProfiles()->firstOrFail();

    Livewire::actingAs($user)->test(Create::class, ['profile' => $profile])
        ->set('partyName', 'Draft only person')
        ->set('note', 'Private unfinished details')
        ->call('saveDraft')
        ->assertHasNoErrors()
        ->assertSee(__('promises.draft_available'));

    expect($profile->records()->count())->toBe(0);

    Livewire::actingAs($otherUser)->test(Create::class, ['profile' => $otherProfile])
        ->assertDontSee(__('promises.draft_available'))
        ->call('resumeDraft')
        ->assertSet('partyName', '');

    Livewire::actingAs($user)->test(Create::class, ['profile' => $profile])
        ->assertSet('partyName', '')
        ->assertSee(__('promises.draft_available'))
        ->call('resumeDraft')
        ->assertSet('partyName', 'Draft only person')
        ->assertSet('note', 'Private unfinished details')
        ->set('amount', '15.00')
        ->call('save')
        ->assertHasNoErrors();

    expect($profile->records()->count())->toBe(1);

    Livewire::actingAs($user)->test(Create::class, ['profile' => $profile])
        ->assertDontSee(__('promises.draft_available'))
        ->set('partyName', 'Discard me')
        ->call('saveDraft')
        ->call('discardDraft')
        ->assertDontSee(__('promises.draft_available'));
});

test('stale capture tabs cannot replace or discard a newer saved draft', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $first = Livewire::actingAs($user)->test(Create::class, ['profile' => $profile]);
    $second = Livewire::actingAs($user)->test(Create::class, ['profile' => $profile]);
    $first->set('partyName', 'First draft')->set('amount', '15.00')->call('saveDraft')->assertHasNoErrors();
    $second->set('partyName', 'Second draft')->call('saveDraft')->assertHasErrors('draft')->assertSet('partyName', 'Second draft');
    $second->call('resumeDraft')->assertSet('partyName', 'First draft')->set('partyName', 'Updated draft')->call('saveDraft')->assertHasNoErrors();
    $first->call('discardDraft')->assertHasErrors('draft');
    $first->call('saveDraft')->assertHasErrors('draft');
    $first->call('save')->assertHasErrors('draft');
    expect($profile->records()->count())->toBe(0);

    $second->call('save')->assertRedirect();
    $first->call('save')->assertHasErrors('draft');
    expect($profile->records()->count())->toBe(1);
    Livewire::actingAs($user)->test(Create::class, ['profile' => $profile])->assertDontSee(__('promises.draft_available'));
});

test('desktop and mobile navigation share the same authorized workspace destinations', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $response = $this->actingAs($user)->get(route('profile.edit'))->assertOk()
        ->assertSee('id="main-content"', false)->assertSee(__('app.skip_to_content'));
    foreach (['today.index', 'promises.index', 'promises.create', 'people.index', 'plans.index'] as $route) {
        expect(substr_count($response->getContent(), 'href="'.route($route, $profile).'"'))->toBeGreaterThanOrEqual(2);
    }
});

test('invalid capture selector values fail without a ledger write', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    Livewire::actingAs($user)->test(Create::class, ['profile' => $profile])->call('selectDirection', 'invalid')->assertStatus(422);
    Livewire::actingAs($user)->test(Create::class, ['profile' => $profile])->call('selectSubjectType', 'invalid')->assertStatus(422);
    expect($profile->records()->count())->toBe(0);
});

test('today review categories and list filters preserve private record and statement scope', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::factory()->create(['profile_id' => $profile->getKey(), 'user_id' => $member->getKey()]);

    $proposed = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'title' => 'Visible proposed movement']);
    $money = Obligation::factory()->for($proposed)->create();
    MoneyMovement::factory()->proposed()->for($money)->create(['recorded_by' => $owner->getKey()]);
    $quantity = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'title' => 'Visible quantity return']);
    Obligation::factory()->for($quantity)->create(['subject_type' => SubjectType::Quantity]);
    $repayment = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'title' => 'Visible unpaid instalment']);
    $instalment = Obligation::factory()->for($repayment)->create();
    Instalment::factory()->for($instalment)->create();

    $private = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'title' => 'Hidden private movement', 'visibility' => RecordVisibility::Private]);
    $privateMoney = Obligation::factory()->for($private)->create();
    MoneyMovement::factory()->proposed()->for($privateMoney)->create(['recorded_by' => $owner->getKey()]);
    $settled = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(), 'title' => 'Completed return']);
    Obligation::factory()->for($settled)->create(['subject_type' => SubjectType::Quantity, 'status' => ObligationStatus::Settled]);

    $ownBatch = ImportBatch::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $member->getKey()]);
    ImportRow::factory()->for($ownBatch, 'batch')->create();
    $otherBatch = ImportBatch::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $owner->getKey()]);
    ImportRow::factory()->count(2)->for($otherBatch, 'batch')->create();

    Livewire::actingAs($member)->test(Index::class, ['profile' => $profile])
        ->assertSee('Visible proposed movement')
        ->assertSee('Visible quantity return')
        ->assertSee('Visible unpaid instalment')
        ->assertDontSee('Hidden private movement')
        ->assertDontSee('Completed return')
        ->assertSee(trans_choice('today.pending_imports', 1))
        ->assertDontSee(trans_choice('today.pending_imports', 3));

    expect(app(RecordAttentionQuery::class)->proposedMovements(
        app(RecordVisibilityQuery::class)->forProfile($profile, $member),
    )->pluck('id')->all())->toBe([$proposed->getKey()]);
});

test('today prioritizes actionable categories and only shows one empty state', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    $this->actingAs($user)->get(route('today.index', $profile))
        ->assertOk()
        ->assertSee(__('today.nothing_to_review'))
        ->assertDontSee(route('promises.index', ['profile' => $profile, 'statusFilter' => 'overdue']), false);

    $overdue = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $user->getKey(), 'title' => 'Priority overdue record']);
    Obligation::factory()->for($overdue)->create(['due_on' => today()->subDay()->toDateString()]);
    $disputed = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $user->getKey(), 'title' => 'Priority disputed record']);
    Obligation::factory()->for($disputed)->create(['status' => ObligationStatus::Disputed]);
    $dueSoon = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $user->getKey(), 'title' => 'Priority upcoming record']);
    Obligation::factory()->for($dueSoon)->create(['due_on' => today()->addDay()->toDateString()]);

    $this->actingAs($user)->get(route('today.index', $profile))
        ->assertOk()
        ->assertSeeInOrder(['Priority overdue record', 'Priority disputed record', 'Priority upcoming record', __('today.goals')])
        ->assertDontSee(__('today.nothing_to_review'))
        ->assertDontSee(route('promises.index', ['profile' => $profile, 'statusFilter' => 'returns']), false);
});
