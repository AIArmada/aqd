<?php

use App\Features\PromiseTracker\Actions\Data\AddBudgetIncomeData;
use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Plans\AddBudgetIncome;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Actions\Plans\RemoveBudgetIncome;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\EntryPoints\Livewire\Plans\Show;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

function biBudget(User $user): BudgetPeriod
{
    $profile = $user->financialProfiles()->firstOrFail();
    $today = CarbonImmutable::today($profile->timezone);

    return app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => $today->toDateString(),
        'endsOn' => $today->addDays(30)->toDateString(),
        'income' => '2000',
        'essentials' => '200',
        'reserve' => '100',
        'currency' => 'MYR',
    ]));
}

test('dated income is stored in period currency within period dates', function () {
    $user = User::factory()->create();
    $period = biBudget($user);
    $today = CarbonImmutable::today($period->profile->timezone)->toDateString();

    $income = app(AddBudgetIncome::class)->handle($user, $period, AddBudgetIncomeData::fromInput([
        'occurredOn' => $today,
        'amount' => '1500.50',
        'label' => 'Salary',
    ], 'MYR'));

    expect($income->amount_minor)->toBe(150050)
        ->and($income->currency)->toBe('MYR')
        ->and($income->label)->toBe('Salary')
        ->and($period->incomeEvents()->count())->toBe(1);
});

test('income outside the period or without amount is rejected', function () {
    $user = User::factory()->create();
    $period = biBudget($user);
    $today = CarbonImmutable::today($period->profile->timezone);

    expect(fn () => app(AddBudgetIncome::class)->handle($user, $period, AddBudgetIncomeData::fromInput([
        'occurredOn' => $today->addDays(60)->toDateString(),
        'amount' => '10.00',
        'label' => null,
    ], 'MYR')))->toThrow(ValidationException::class);

    expect(fn () => AddBudgetIncomeData::fromInput([
        'occurredOn' => $today->toDateString(),
        'amount' => '0',
        'label' => null,
    ], 'MYR'))->toThrow(ValidationException::class);
});

test('viewers cannot add or remove income', function () {
    $owner = User::factory()->create();
    $period = biBudget($owner);
    $profile = $period->profile;
    $viewer = User::factory()->create();
    ProfileMember::query()->forceCreate(['profile_id' => $profile->getKey(), 'user_id' => $viewer->getKey(), 'role' => MemberRole::Viewer]);
    $today = CarbonImmutable::today($profile->timezone)->toDateString();
    $income = app(AddBudgetIncome::class)->handle($owner, $period, AddBudgetIncomeData::fromInput([
        'occurredOn' => $today,
        'amount' => '10.00',
        'label' => null,
    ], 'MYR'));

    expect(fn () => app(AddBudgetIncome::class)->handle($viewer, $period, AddBudgetIncomeData::fromInput([
        'occurredOn' => $today,
        'amount' => '10.00',
        'label' => null,
    ], 'MYR')))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RemoveBudgetIncome::class)->handle($viewer, $period, $income))->toThrow(AuthorizationException::class);

    app(RemoveBudgetIncome::class)->handle($owner, $period, $income);

    expect($period->incomeEvents()->count())->toBe(0);
});

test('plan page manages income and renders forecast sections', function () {
    $user = User::factory()->create();
    $period = biBudget($user);
    $profile = $period->profile;
    $today = CarbonImmutable::today($profile->timezone)->toDateString();

    $this->actingAs($user);
    Livewire::test(Show::class, ['profile' => $profile, 'budgetPeriod' => $period])
        ->set('incomeDate', $today)
        ->set('incomeAmount', '1500.00')
        ->set('incomeLabel', 'Salary')
        ->call('addIncome')
        ->assertSee(__('plans.cash_flow'))
        ->assertSee(__('plans.scenarios'))
        ->assertSee(__('plans.prelending_title'))
        ->assertSee(__('plans.insights_title'))
        ->assertSee(__('plans.assumption_confirmed_only'));

    expect($period->incomeEvents()->count())->toBe(1);

    $incomeId = $period->incomeEvents()->sole()->getKey();
    Livewire::test(Show::class, ['profile' => $profile, 'budgetPeriod' => $period])
        ->call('removeIncome', (string) $incomeId)
        ->assertOk();

    expect($period->incomeEvents()->count())->toBe(0);
});
