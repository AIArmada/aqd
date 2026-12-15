<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Queries\DueDateQuery;
use App\Features\PromiseTracker\Domain\Queries\PartyStatement;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

test('household calendar lists visible dated items and isolates private records', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = User::factory()->create();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $today = today($profile->timezone);

    $shared = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Shared landlord',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'dueOn' => $today->addDays(5)->toDateString(),
        'visibility' => 'shared',
    ], 'MYR'));
    app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'SecretPrivate',
        'direction' => Direction::Payable->value,
        'amount' => '200.00',
        'dueOn' => $today->addDays(4)->toDateString(),
        'visibility' => 'private',
    ], 'MYR'));
    app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'MaybeShared',
        'direction' => Direction::Payable->value,
        'amount' => '300.00',
        'dueOn' => $today->addDays(3)->toDateString(),
        'visibility' => 'shared',
        'kind' => ObligationKind::Conditional->value,
    ], 'MYR'));

    $instalmentRecord = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'InstalmentPlan',
        'direction' => Direction::Payable->value,
        'amount' => '300.00',
        'visibility' => 'shared',
    ], 'MYR'));
    $instalmentRecord->obligations->sole()->instalments()->forceCreate([
        'sequence' => 1,
        'due_on' => $today->addDays(2)->toDateString(),
        'amount_minor' => 10000,
        'paid_minor' => 0,
        'currency' => 'MYR',
    ]);

    $visibility = app(RecordVisibilityQuery::class);
    $query = $dates = app(DueDateQuery::class);

    $memberCalendar = $dates->upcomingCalendar($visibility->forProfile($profile, $member), $profile, 14);
    $ownerCalendar = $query->upcomingCalendar($visibility->forProfile($profile, $owner), $profile, 14);

    expect(array_column($memberCalendar, 'title'))->toBe(['InstalmentPlan', 'Shared landlord'])
        ->and($memberCalendar[0]['date'])->toBe($today->addDays(2)->toDateString())
        ->and(array_column($ownerCalendar, 'title'))->toContain('SecretPrivate')
        ->and(array_column($ownerCalendar, 'title'))->not->toContain('MaybeShared')
        ->and($shared->obligations->sole()->getKey())->not->toBeNull();
});

test('party statement separates inactive conditional exposure from payable balances', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $today = today($profile->timezone);

    app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'StatementParty',
        'direction' => Direction::Payable->value,
        'amount' => '400.00',
        'dueOn' => $today->addDays(6)->toDateString(),
        'kind' => ObligationKind::Conditional->value,
    ], 'MYR'));

    $party = Party::query()->where('profile_id', $profile->getKey())->where('display_name', 'StatementParty')->firstOrFail();
    $handle = fopen('php://temp', 'r+b');
    app(PartyStatement::class)->write($party, $owner, $handle);
    rewind($handle);
    $csv = (string) stream_get_contents($handle);
    fclose($handle);

    expect($csv)->toContain('current_balance,,,,inactive,,,MYR,40000')
        ->and($csv)->not->toContain('current_balance,,,,to_pay,,,MYR,40000');
});
