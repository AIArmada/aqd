<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\RecordArchiveFilter;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\DueDateQuery;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\ProfileTotals;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Index as PromisesIndex;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('home filters use one partition for overdue and due soon records', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $profile = $user->financialProfiles()->firstOrFail();
    $makeRecord = function (string $title, ?string $dueOn, ObligationStatus $status = ObligationStatus::Open, bool $archived = false) use ($profile, $user) {
        $record = $profile->records()->create([
            'created_by' => $user->getKey(),
            'title' => $title,
            'note' => null,
            'is_archived' => $archived,
        ]);
        $obligation = $record->obligations()->create([
            'direction' => Direction::Payable,
            'title' => $title,
            'status' => $status,
            'subject_type' => SubjectType::Commitment,
            'due_on' => $dueOn,
        ]);
        $obligation->commitmentSubject()->create([
            'done_criteria' => 'Finish the promise.',
            'completed_at' => $status === ObligationStatus::Settled ? now() : null,
        ]);

        return $record;
    };

    $open = $makeRecord('Open promise', null);
    $settled = $makeRecord('Settled promise', null, ObligationStatus::Settled);
    $overdue = $makeRecord('Overdue promise', today()->subDay()->toDateString());
    $dueSoon = $makeRecord('Due soon promise', today()->addDay()->toDateString());
    $archived = $makeRecord('Archived promise', null, ObligationStatus::Open, true);

    $dueDateQuery = app(DueDateQuery::class);
    $overdueIds = $dueDateQuery->overdue($profile->records()->getQuery(), $profile)->pluck('records.id');
    $dueSoonIds = $dueDateQuery->dueSoon($profile->records()->getQuery(), $profile)->pluck('records.id');

    expect($overdueIds->all())->toBe([$overdue->getKey()])
        ->and($dueSoonIds->all())->toBe([$dueSoon->getKey()])
        ->and($overdueIds->intersect($dueSoonIds))->toBeEmpty();

    $component = new PromisesIndex;
    $component->mount($profile);
    $viewData = app()->call($component->render(...))->getData();

    expect($viewData['filterCounts']->all())->toMatchArray([
        RecordArchiveFilter::Active->value => 4,
        RecordArchiveFilter::Archived->value => 1,
        RecordArchiveFilter::Open->value => 3,
        RecordArchiveFilter::Settled->value => 1,
        RecordArchiveFilter::DueSoon->value => 1,
        RecordArchiveFilter::Overdue->value => 1,
        RecordArchiveFilter::All->value => 5,
    ]);

    $sortedRecordIds = $viewData['records']->pluck('id')->all();
    expect($sortedRecordIds[0])->toBe($overdue->getKey())
        ->and(array_values(array_intersect($sortedRecordIds, [
            $open->getKey(),
            $dueSoon->getKey(),
            $settled->getKey(),
        ])))->toHaveCount(3);

    foreach ([
        RecordArchiveFilter::Open->value => [$open, $overdue, $dueSoon],
        RecordArchiveFilter::Settled->value => [$settled],
        RecordArchiveFilter::DueSoon->value => [$dueSoon],
        RecordArchiveFilter::Overdue->value => [$overdue],
        RecordArchiveFilter::Archived->value => [$archived],
    ] as $filter => $expectedRecords) {
        $component->statusFilter = $filter;
        $records = app()->call($component->render(...))->getData()['records'];

        $recordIds = $records->pluck('id')->all();
        $expectedIds = array_map(
            static fn ($record): string => $record->getKey(),
            $expectedRecords,
        );

        expect(array_diff($recordIds, $expectedIds))->toBe([])
            ->and(array_diff($expectedIds, $recordIds))->toBe([]);

        if (in_array($overdue->getKey(), $expectedIds, true)) {
            expect($recordIds[0])->toBe($overdue->getKey());
        }
    }
});

test('promise filters wrap instead of extending the row beyond a narrow viewport', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    $component = Livewire::actingAs($user)->test(PromisesIndex::class, ['profile' => $profile]);

    expect($component->html())->toContain('flex flex-wrap gap-3 text-sm');
});

test('money promise rows render borrowed charges and paid breakdown amounts', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Breakdown promise',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::Fee,
        'amount_minor' => 1000,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);
    $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 2000,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);

    $page = Livewire::actingAs($user)->test(PromisesIndex::class, ['profile' => $profile]);

    $page->assertSee(__('promises.breakdown.borrowed'))
        ->assertSee(__('promises.breakdown.charges'))
        ->assertSee(__('promises.breakdown.paid'))
        ->assertSee(Money::display(10000, 'MYR'))
        ->assertSee(Money::display(1000, 'MYR'))
        ->assertSee(Money::display(2000, 'MYR'));
});

test('outstanding balances batch confirmed movements and cache empty obligations', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $first = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'First',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'))->obligations->firstOrFail();
    $second = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Second',
        'direction' => Direction::Receivable->value,
        'amount' => '25.00',
    ], 'MYR'))->obligations->firstOrFail();
    $empty = Obligation::factory()->create(['record_id' => $first->record_id]);
    $first->moneyMovements()->create([
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 2000,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);
    $first->moneyMovements()->create([
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 3000,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Proposed,
        'recorded_by' => $user->getKey(),
    ]);

    $balances = app(OutstandingBalance::class);
    $balances->forget($first);
    $balances->forget($second);
    $balances->forget($empty);

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        expect($balances->forObligations(collect([$first, $second, $empty, $first])))->toBe([
            $first->getKey() => ['MYR' => 8000],
            $second->getKey() => ['MYR' => 2500],
            $empty->getKey() => [],
        ])->and(DB::getQueryLog())->toHaveCount(1);

        expect($balances->forObligation($empty))->toBe([])
            ->and($balances->forObligation($first))->toBe(['MYR' => 8000])
            ->and(DB::getQueryLog())->toHaveCount(1);

        $balances->forget($first);
        expect($balances->forObligations(collect([$second, $first])))->toBe([
            $second->getKey() => ['MYR' => 2500],
            $first->getKey() => ['MYR' => 8000],
        ])->and(DB::getQueryLog())->toHaveCount(2);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

test('promise pagination keeps overdue records first and searches the entire profile', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $old = Record::factory()->create([
        'profile_id' => $profile->getKey(),
        'title' => 'Overdue oldest',
        'created_at' => now()->subMonth(),
    ]);
    $old->obligations()->create([
        'title' => 'Overdue',
        'direction' => Direction::Payable,
        'status' => ObligationStatus::Open,
        'subject_type' => SubjectType::Commitment,
        'due_on' => today()->subDay(),
    ]);
    Record::factory()->count(30)->create([
        'profile_id' => $profile->getKey(),
        'title' => 'Regular record',
    ]);
    $other = User::factory()->create();
    Record::factory()->create([
        'profile_id' => $other->financialProfiles()->firstOrFail()->getKey(),
        'title' => 'Overdue other profile',
    ]);

    $component = Livewire::actingAs($user)->test(PromisesIndex::class, ['profile' => $profile]);
    $component->assertSee('Overdue oldest')
        ->assertDontSee('Overdue other profile')
        ->call('setPage', 2)
        ->assertDontSee('Overdue oldest')
        ->set('search', 'Overdue')
        ->assertSee('Overdue oldest')
        ->assertDontSee('Regular record')
        ->assertDontSee('Overdue other profile');
});

test('profile totals aggregate each obligation before classifying reversed balances', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Payable',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'))->obligations->firstOrFail();
    $reversed = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Reversed payable',
        'direction' => Direction::Payable->value,
        'amount' => '25.00',
    ], 'MYR'))->obligations->firstOrFail();
    $reversed->moneyMovements()->create([
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 3000,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);
    $other = User::factory()->create();

    expect(app(ProfileTotals::class)->forProfile($profile, $user))->toBe([
        'to_pay' => ['MYR' => 10000],
        'to_receive' => ['MYR' => 500],
    ])->and(app(ProfileTotals::class)->forProfile($profile, $other))->toBe([
        'to_pay' => [],
        'to_receive' => [],
    ]);
});

test('due date partition follows the workspace date on both sides of UTC midnight', function () {
    $this->travelTo(Carbon::parse('2026-05-20 16:30:00', 'UTC'));

    foreach (['Asia/Kuala_Lumpur' => true, 'America/Los_Angeles' => false] as $timezone => $isOverdue) {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $profile->forceFill(['timezone' => $timezone])->save();
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Midnight due promise',
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
            'dueOn' => '2026-05-20',
        ], 'MYR'));
        $horizon = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Seven day horizon',
            'direction' => Direction::Payable->value,
            'amount' => '20.00',
            'dueOn' => '2026-05-28',
        ], 'MYR'));

        $dates = app(DueDateQuery::class);
        expect($dates->recordIsOverdue($record))->toBe($isOverdue)
            ->and($dates->overdue($profile->records()->getQuery(), $profile)->whereKey($record->getKey())->exists())->toBe($isOverdue)
            ->and($dates->dueSoon($profile->records()->getQuery(), $profile)->whereKey($record->getKey())->exists())->toBe(! $isOverdue)
            ->and((bool) $dates->withOverdue($profile->records()->getQuery(), $profile)->whereKey($record->getKey())->firstOrFail()->getAttribute('is_overdue'))->toBe($isOverdue)
            ->and($dates->dueSoon($profile->records()->getQuery(), $profile)->whereKey($horizon->getKey())->exists())->toBe($isOverdue);

        $page = $this->actingAs($user)->get(route('today.index', $profile))->assertOk();
        if ($isOverdue) {
            $page->assertSeeInOrder([__('promises.filters.overdue'), 'Midnight due promise', __('promises.filters.due-soon'), 'Seven day horizon']);
        } else {
            $page->assertSeeInOrder([__('promises.filters.due-soon'), 'Midnight due promise'])
                ->assertDontSee('Seven day horizon')
                ->assertDontSee(route('promises.index', ['profile' => $profile, 'statusFilter' => 'overdue']), false);
        }
    }
});
