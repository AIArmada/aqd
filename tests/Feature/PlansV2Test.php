<?php

use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Actions\Plans\GeneratePlan;
use App\Features\PromiseTracker\Actions\Profiles\RemoveMember;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Queries\PlanProgress;
use App\Features\PromiseTracker\Domain\Queries\PromiseFreeProjection;
use App\Features\PromiseTracker\EntryPoints\Livewire\Plans\Index;
use App\Features\PromiseTracker\EntryPoints\Livewire\Plans\Show;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: Obligation} */
function planPromise(User $user, string $party, string $amount, string $dueOn): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $party,
        'direction' => Direction::Payable->value,
        'amount' => $amount,
        'dueOn' => $dueOn,
    ], 'MYR'));

    return [$record, $record->obligations->firstOrFail()];
}

function planBudget(User $user, string $income, int $offsetDays = 0, string $essentials = '0', string $reserve = '0'): BudgetPeriod
{
    $profile = $user->financialProfiles()->firstOrFail();

    return app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => today()->addDays($offsetDays)->toDateString(),
        'endsOn' => today()->addDays($offsetDays + 30)->toDateString(),
        'income' => $income,
        'essentials' => $essentials,
        'reserve' => $reserve,
        'currency' => 'MYR',
    ]));
}

test('budget values parse as major units and reject unsupported precision', function () {
    $user = User::factory()->create();
    $period = planBudget($user, '3500');

    expect($period->income_minor)->toBe(350000);
    expect(fn () => CreateBudgetPeriodData::fromInput([
        'startsOn' => today()->toDateString(),
        'endsOn' => today()->addDays(30)->toDateString(),
        'income' => '1.001',
        'essentials' => '0',
        'reserve' => '0',
        'currency' => 'MYR',
    ]))->toThrow(ValidationException::class);
});

test('due date, snowball, and avalanche strategies order allocations as specified', function () {
    $user = User::factory()->create();
    [, $dueSoon] = planPromise($user, 'Due soon', '100.00', today()->addDay()->toDateString());
    [, $small] = planPromise($user, 'Small', '20.00', today()->addDays(5)->toDateString());
    [, $daily] = planPromise($user, 'Daily rate', '80.00', today()->addDays(10)->toDateString());
    [, $yearly] = planPromise($user, 'Yearly rate', '80.00', today()->addDays(2)->toDateString());
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $daily->getKey(),
        'kind' => 'interest',
        'basis' => 'reducing_simple',
        'period' => 'daily',
        'rate' => '0.00100000',
    ]);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $yearly->getKey(),
        'kind' => 'interest',
        'basis' => 'reducing_simple',
        'period' => 'yearly',
        'rate' => '0.10000000',
    ]);

    $dueDatePlan = app(GeneratePlan::class)->handle($user, planBudget($user, '50.00'), PlanStrategy::DueDate);
    $snowballPlan = app(GeneratePlan::class)->handle($user, planBudget($user, '20.00', 31), PlanStrategy::Snowball);
    $avalanchePlan = app(GeneratePlan::class)->handle($user, planBudget($user, '50.00', 62), PlanStrategy::Avalanche);

    expect($dueDatePlan->allocations->firstOrFail()->obligation_id)->toBe($dueSoon->getKey())
        ->and($snowballPlan->allocations->firstOrFail()->obligation_id)->toBe($small->getKey())
        ->and($avalanchePlan->allocations->firstOrFail()->obligation_id)->toBe($daily->getKey())
        ->and($avalanchePlan->strategy)->toBe(PlanStrategy::Avalanche);
});

test('instalments cap a period allocation at arrears plus instalments due in the period', function () {
    $user = User::factory()->create();
    [, $obligation] = planPromise($user, 'Scheduled promise', '100.00', today()->addDays(90)->toDateString());
    $obligation->instalments()->createMany([
        ['sequence' => 1, 'due_on' => today()->subDay(), 'amount_minor' => 2000, 'currency' => 'MYR', 'paid_minor' => 0],
        ['sequence' => 2, 'due_on' => today()->addDays(5), 'amount_minor' => 1500, 'currency' => 'MYR', 'paid_minor' => 0],
        ['sequence' => 3, 'due_on' => today()->addDays(45), 'amount_minor' => 6500, 'currency' => 'MYR', 'paid_minor' => 0],
    ]);

    $plan = app(GeneratePlan::class)->handle($user, planBudget($user, '100.00'));

    expect($plan->allocations->firstOrFail()->planned_minor)->toBe(3500);
});

test('promise-free projection is deterministic and estimates monthly reducing charges', function () {
    $user = User::factory()->create();
    [, $obligation] = planPromise($user, 'Projection promise', '120.00', today()->addDay()->toDateString());
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'kind' => 'interest',
        'basis' => 'reducing_simple',
        'period' => 'monthly',
        'rate' => '0.01000000',
    ]);
    $period = planBudget($user, '60.00');

    $projection = app(PromiseFreeProjection::class)->forPeriod($user, $period, PlanStrategy::DueDate);

    expect($projection['months_to_free'])->toBe(3)
        ->and($projection['total_estimated_charges_minor'])->toBe(183)
        ->and($projection['extra_months_to_free'])->toBe(2)
        ->and($projection['months_earlier'])->toBe(1)
        ->and($projection['charges_saved_minor'])->toBe(8);
});

test('promise-free projection uses repayment capacity after essentials and reserve', function () {
    $user = User::factory()->create();
    planPromise($user, 'Capacity check', '50.00', today()->addDay()->toDateString());
    $period = planBudget($user, '100.00', 0, '70.00', '10.00');

    $projection = app(PromiseFreeProjection::class)->forPeriod($user, $period, PlanStrategy::DueDate);

    expect($period->capacity())->toBe(2000)
        ->and($projection['months_to_free'])->toBe(3)
        ->and($projection['extra_capacity_minor'])->toBe(2200);
});

test('an authenticated user can open a budget period through the plans route', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $period = planBudget($user, '3500.00');

    $this->actingAs($user)
        ->get(route('plans.show', ['profile' => $profile, 'budgetPeriod' => $period]))
        ->assertOk()
        ->assertSee('Repayment plan');
});

test('the plans route returns not found for a budget period from another profile', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $otherProfile = FinancialProfile::factory()->create();
    $otherPeriod = BudgetPeriod::factory()->create(['profile_id' => $otherProfile->getKey()]);

    $this->actingAs($user)
        ->get(route('plans.show', ['profile' => $profile, 'budgetPeriod' => $otherPeriod]))
        ->assertNotFound();
});

test('promise-free projection stops estimated charges at the lifetime cap', function () {
    $user = User::factory()->create();
    [, $obligation] = planPromise($user, 'Capped projection', '100.00', today()->addDay()->toDateString());
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.01000000',
        'cap_minor' => 100,
    ]);
    $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::InterestCharge,
        'amount_minor' => 50,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);

    $projection = app(PromiseFreeProjection::class)->forPeriod($user, planBudget($user, '5.00'), PlanStrategy::DueDate);

    expect($projection['total_estimated_charges_minor'])->toBe(50);
});

test('promise-free projection adds no charge while each obligation is inside its grace period', function () {
    $user = User::factory()->create();
    [, $obligation] = planPromise($user, 'Grace projection', '20.00', today()->addDay()->toDateString());
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => today()->toDateString()]);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.01000000',
        'grace_days' => 60,
    ]);

    $projection = app(PromiseFreeProjection::class)->forPeriod($user, planBudget($user, '20.00'), PlanStrategy::DueDate);

    expect($projection['months_to_free'])->toBe(1)
        ->and($projection['total_estimated_charges_minor'])->toBe(0);
});

test('repayment plan aggregates caps and progress across obligations without per-obligation queries', function () {
    $user = User::factory()->create();
    [, $first] = planPromise($user, 'Partially paid', '100.00', today()->toDateString());
    [, $second] = planPromise($user, 'No schedule', '50.00', today()->addDay()->toDateString());
    [, $future] = planPromise($user, 'Future only', '20.00', today()->addDays(45)->toDateString());
    $first->instalments()->createMany([
        ['sequence' => 1, 'due_on' => today()->subDay(), 'amount_minor' => 3000, 'currency' => 'MYR', 'paid_minor' => 1000],
        ['sequence' => 2, 'due_on' => today()->addDay(), 'amount_minor' => 1000, 'currency' => 'MYR', 'paid_minor' => 1000],
        ['sequence' => 3, 'due_on' => today()->addDays(60), 'amount_minor' => 6000, 'currency' => 'MYR', 'paid_minor' => 0],
    ]);
    $future->instalments()->create([
        'sequence' => 1, 'due_on' => today()->addDays(45), 'amount_minor' => 2000, 'currency' => 'MYR', 'paid_minor' => 0,
    ]);
    $period = planBudget($user, '200.00');
    $plan = app(GeneratePlan::class)->handle($user, $period);
    $allocations = $plan->allocations->keyBy('obligation_id');

    expect($allocations->get($first->getKey())->planned_minor)->toBe(2000)
        ->and($allocations->get($second->getKey())->planned_minor)->toBe(5000)
        ->and($allocations->has($future->getKey()))->toBeFalse();

    foreach ([$first, $second] as $obligation) {
        $obligation->moneyMovements()->create([
            'entry' => MoneyEntry::Payment,
            'amount_minor' => 500,
            'currency' => 'MYR',
            'occurred_on' => today(),
            'status' => MovementStatus::Confirmed,
            'recorded_by' => $user->getKey(),
        ]);
        $obligation->moneyMovements()->create([
            'entry' => MoneyEntry::Payment,
            'amount_minor' => 700,
            'currency' => 'MYR',
            'occurred_on' => today()->addDays(45),
            'status' => MovementStatus::Confirmed,
            'recorded_by' => $user->getKey(),
        ]);
    }

    $plan->load('budgetPeriod', 'allocations.obligation');
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $progress = app(PlanProgress::class)->forPlan($plan);

        expect($progress[$allocations->get($first->getKey())->getKey()])->toBe(['planned_minor' => 2000, 'paid_minor' => 500])
            ->and($progress[$allocations->get($second->getKey())->getKey()])->toBe(['planned_minor' => 5000, 'paid_minor' => 500])
            ->and(DB::getQueryLog())->toHaveCount(1);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

test('regenerating a repayment plan leaves exactly one active plan per user and budget period', function () {
    $user = User::factory()->create();
    $period = planBudget($user, '100.00');
    planPromise($user, 'Repayment', '75.00', today()->toDateString());
    $generator = app(GeneratePlan::class);
    $first = $generator->handle($user, $period);
    $second = $generator->handle($user, $period, PlanStrategy::Snowball);

    expect($first->fresh()->status)->toBe(PlanStatus::Superseded)
        ->and($second->fresh()->status)->toBe(PlanStatus::Active)
        ->and($period->repaymentPlans()->where('status', PlanStatus::Active->value)->count())->toBe(1);

    expect(fn () => DB::transaction(fn () => $period->repaymentPlans()->create([
        'generated_by' => $user->getKey(),
        'status' => PlanStatus::Active,
        'strategy' => PlanStrategy::DueDate,
        'generated_at' => now(),
    ])))->toThrow(QueryException::class);
    expect($period->repaymentPlans()->count())->toBe(2);
});

test('hydrated plan pages deny access after workspace membership is revoked', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $period = planBudget($owner, '150.00');
    $member = ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);

    $this->actingAs($editor);
    $index = Livewire::test(Index::class, ['profile' => $profile])->assertOk();
    $show = Livewire::test(Show::class, ['profile' => $profile, 'budgetPeriod' => $period])->assertOk();

    app(RemoveMember::class)->handle($owner, $member);

    $index->call('$refresh')->assertForbidden();
    $show->call('$refresh')->assertForbidden();
});

test('projection distinguishes an actual payoff at the horizon from an unresolved balance', function () {
    $user = User::factory()->create();
    planPromise($user, 'Long repayment', '600.00', today()->addDay()->toDateString());
    $period = planBudget($user, '1.00');

    $projection = app(PromiseFreeProjection::class)->forPeriod($user, $period, PlanStrategy::DueDate);

    expect($projection['months_to_free'])->toBe(600)
        ->and($projection['extra_months_to_free'])->toBe(546)
        ->and($projection['months_earlier'])->toBe(54);

    planPromise($user, 'Additional balance', '1.00', today()->addDay()->toDateString());

    $projection = app(PromiseFreeProjection::class)->forPeriod($user, $period, PlanStrategy::DueDate);

    expect($projection['months_to_free'])->toBeNull()
        ->and($projection['extra_months_to_free'])->toBe(547)
        ->and($projection['months_earlier'])->toBeNull()
        ->and($projection['charges_saved_minor'])->toBeNull();
});

test('zero repayment capacity does not display an invented payoff date or savings', function () {
    $user = User::factory()->create();
    planPromise($user, 'Unfunded repayment', '100.00', today()->addDay()->toDateString());
    $period = planBudget($user, '0');
    $profile = $user->financialProfiles()->firstOrFail();

    $projection = app(PromiseFreeProjection::class)->forPeriod($user, $period, PlanStrategy::DueDate);

    expect($projection['months_to_free'])->toBeNull()
        ->and($projection['extra_months_to_free'])->toBeNull()
        ->and($projection['months_earlier'])->toBeNull()
        ->and($projection['charges_saved_minor'])->toBeNull();

    $this->actingAs($user)
        ->get(route('plans.show', ['profile' => $profile, 'budgetPeriod' => $period]))
        ->assertOk()
        ->assertSee(__('plans.beyond_horizon'))
        ->assertSee(__('plans.horizon_charges'))
        ->assertDontSee(__('plans.months_earlier', ['months' => 0, 'amount' => 'MYR 0.00']));
});

test('projection grace periods use the workspace calendar date across midnight', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 16:30:00', 'UTC'));
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->update(['timezone' => 'Asia/Kuala_Lumpur']);
    [, $obligation] = planPromise($user, 'Local grace period', '20.00', '2026-12-17');
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-11-16']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'kind' => 'interest',
        'basis' => 'reducing_simple',
        'period' => 'monthly',
        'rate' => '0.10000000',
        'grace_days' => 60,
    ]);

    $projection = app(PromiseFreeProjection::class)->forPeriod($user, planBudget($user, '10.00'), PlanStrategy::DueDate);

    expect($projection['months_to_free'])->toBe(3)
        ->and($projection['total_estimated_charges_minor'])->toBe(110);
});

test('projection applies a finite charge cap before narrowing oversized charge arithmetic', function () {
    $user = User::factory()->create();
    [, $obligation] = planPromise($user, 'Capped large amount', '100000000000000.00', today()->addDay()->toDateString());
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '1000.00000000',
        'cap_minor' => 1,
    ]);

    $projection = app(PromiseFreeProjection::class)->forPeriod($user, planBudget($user, '100000000000000.01'), PlanStrategy::DueDate);

    expect($projection['months_to_free'])->toBe(1)
        ->and($projection['total_estimated_charges_minor'])->toBe(1);
});

test('budget period defaults follow the workspace calendar date', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 16:30:00', 'UTC'));
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->update(['timezone' => 'Asia/Kuala_Lumpur']);

    $this->actingAs($user);
    Livewire::test(Index::class, ['profile' => $profile])
        ->assertSet('startsOn', '2026-12-16')
        ->assertSet('endsOn', '2027-01-15');
});

test('saved repayment plans and their export activity are private to the generating workspace member', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    [, $private] = planPromise($owner, 'Owner private debt', '75.00', today()->addDay()->toDateString());
    $shared = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Shared debt',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'dueOn' => today()->addDays(2)->toDateString(),
        'visibility' => RecordVisibility::Shared->value,
    ], 'MYR'))->obligations()->sole();
    $period = planBudget($owner, '100.00');
    $generator = app(GeneratePlan::class);
    $ownerPlan = $generator->handle($owner, $period, PlanStrategy::Snowball);

    expect($ownerPlan->allocations()->where('obligation_id', $private->getKey())->sole()->planned_minor)->toBe(7500)
        ->and($ownerPlan->allocations()->where('obligation_id', $shared->getKey())->sole()->planned_minor)->toBe(2500);

    $this->actingAs($editor);
    Livewire::test(Show::class, ['profile' => $profile, 'budgetPeriod' => $period])
        ->assertSet('strategy', PlanStrategy::DueDate->value)
        ->assertSee(__('plans.generate_prompt'))
        ->assertDontSee($private->title);
    $editorPlan = $generator->handle($editor, $period, PlanStrategy::Avalanche);

    expect($editorPlan->allocations()->sole()->obligation_id)->toBe($shared->getKey())
        ->and($editorPlan->allocations()->sole()->planned_minor)->toBe(10000)
        ->and($ownerPlan->fresh()->status)->toBe(PlanStatus::Infeasible)
        ->and($period->repaymentPlans()->where('status', PlanStatus::Active->value)->count())->toBe(1);

    Livewire::test(Show::class, ['profile' => $profile, 'budgetPeriod' => $period])
        ->assertSet('strategy', PlanStrategy::Avalanche->value)
        ->assertSee($shared->title)
        ->assertDontSee($private->title);
    $editorActivity = $this->get(route('profile.exports.json', $profile))->assertOk()->json('activity');
    $editorSubjects = collect($editorActivity)->pluck('subject_id')->all();
    expect($editorSubjects)->toContain($editorPlan->getKey())->not->toContain($ownerPlan->getKey());

    $this->actingAs($owner);
    Livewire::test(Show::class, ['profile' => $profile, 'budgetPeriod' => $period])
        ->assertSet('strategy', PlanStrategy::Snowball->value)
        ->assertSee($private->title);
    $ownerActivity = $this->get(route('profile.exports.json', $profile))->assertOk()->json('activity');
    $ownerSubjects = collect($ownerActivity)->pluck('subject_id')->all();
    expect($ownerSubjects)->toContain($ownerPlan->getKey())->not->toContain($editorPlan->getKey());
});

test('repayment allocations and projections use the current monetary direction after overpayment', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $date = today($profile->timezone)->toDateString();
    $refund = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Refund owed',
        'direction' => Direction::Receivable->value,
        'amount' => '100.00',
    ], 'MYR'))->obligations()->sole();
    [, $credit] = planPromise($user, 'Refund expected', '50.00', $date);
    $writer = app(RecordMoneyMovement::class);
    $writer->handle($user, $refund, RecordMovementData::confirmed(12500, 'MYR', MoneyEntry::Collection, $date, allowOverpayment: true));
    $writer->handle($user, $credit, RecordMovementData::confirmed(6000, 'MYR', MoneyEntry::Payment, $date, allowOverpayment: true));
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $refund->getKey(),
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
    ]);
    $period = planBudget($user, '10.00');
    $plan = app(GeneratePlan::class)->handle($user, $period, PlanStrategy::Avalanche);
    $allocation = $plan->allocations()->sole();

    expect($allocation->obligation_id)->toBe($refund->getKey())
        ->and($allocation->planned_minor)->toBe(1000)
        ->and(app(PlanProgress::class)->forPlan($plan)[$allocation->getKey()]['paid_minor'])->toBe(0);

    $projection = app(PromiseFreeProjection::class)->forPeriod($user, $period, PlanStrategy::Avalanche);
    expect($projection['months_to_free'])->toBe(3)
        ->and($projection['total_estimated_charges_minor'])->toBe(0)
        ->and($projection['collect_first'])->toBe([['title' => 'Refund expected', 'party' => 'Refund expected', 'amount_minor' => 1000, 'currency' => 'MYR']]);

    $writer->handle($user, $refund, RecordMovementData::settlement(500, 'MYR', $date));

    expect(app(PlanProgress::class)->forPlan($plan)[$allocation->getKey()]['paid_minor'])->toBe(500);
});

test('duplicate budget period dates return validation without replacing the original', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $original = planBudget($user, '100.00');

    expect(fn () => planBudget($user, '200.00'))->toThrow(ValidationException::class, __('plans.duplicate_period'));
    Livewire::actingAs($user)->test(Index::class, ['profile' => $profile])
        ->set('startsOn', $original->starts_on->toDateString())
        ->set('endsOn', $original->ends_on->toDateString())
        ->set('income', '200.00')
        ->set('essentials', '0')
        ->set('reserve', '0')
        ->call('createPeriod')
        ->assertHasErrors(['startsOn'])
        ->assertSee(__('plans.duplicate_period'));

    expect($profile->budgetPeriods()->count())->toBe(1)
        ->and($original->refresh()->income_minor)->toBe(10000);

    $other = User::factory()->create();
    expect(planBudget($other, '200.00')->income_minor)->toBe(20000);
});
