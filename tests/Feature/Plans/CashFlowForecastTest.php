<?php

use App\Features\PromiseTracker\Actions\Data\AddBudgetIncomeData;
use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Obligations\DisputeObligation;
use App\Features\PromiseTracker\Actions\Obligations\PauseObligation;
use App\Features\PromiseTracker\Actions\Plans\AddBudgetIncome;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Domain\Queries\CashFlowForecast;
use App\Features\PromiseTracker\Models\BudgetIncomeEvent;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: Obligation} */
function cfPromise(User $user, string $party, string $amount, ?string $dueOn, Direction $direction = Direction::Payable): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $party,
        'direction' => $direction->value,
        'amount' => $amount,
        'dueOn' => $dueOn,
    ], 'MYR'));

    return [$record, $record->obligations->firstOrFail()];
}

function cfToday(User $user): CarbonImmutable
{
    $profile = $user->financialProfiles()->firstOrFail();

    return CarbonImmutable::today($profile->timezone);
}

function cfBudget(User $user, string $income = '0', string $essentials = '0', string $reserve = '0'): BudgetPeriod
{
    $profile = $user->financialProfiles()->firstOrFail();
    $today = CarbonImmutable::today($profile->timezone);

    return app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => $today->toDateString(),
        'endsOn' => $today->addDays(30)->toDateString(),
        'income' => $income,
        'essentials' => $essentials,
        'reserve' => $reserve,
        'currency' => 'MYR',
    ]));
}

function cfIncome(User $user, BudgetPeriod $period, string $date, string $amount, string $label = 'Salary'): BudgetIncomeEvent
{
    return app(AddBudgetIncome::class)->handle($user, $period, AddBudgetIncomeData::fromInput([
        'occurredOn' => $date,
        'amount' => $amount,
        'label' => $label,
    ], $period->currency));
}

function cfDay(array $forecast, string $date): array
{
    foreach ($forecast['days'] as $day) {
        if ($day['date'] === $date) {
            return $day;
        }
    }

    throw new RuntimeException('Missing forecast day '.$date);
}

test('payday after due date produces an exact dated shortfall', function () {
    $user = User::factory()->create();
    cfPromise($user, 'Landlord', '1000.00', cfToday($user)->addDays(5)->toDateString());
    $period = cfBudget($user, '3000.00', '500.00', '100.00');
    cfIncome($user, $period, cfToday($user)->addDays(10)->toDateString(), '3000.00');

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period);

    expect($forecast['feasible'])->toBeFalse()
        ->and($forecast['first_shortfall_on'])->toBe(cfToday($user)->toDateString())
        ->and($forecast['shortfall_dates'])->toContain(cfToday($user)->addDays(5)->toDateString())
        ->and($forecast['protected_minor'])->toBe(60000)
        ->and($forecast['total_income_minor'])->toBe(300000)
        ->and($forecast['total_required_minor'])->toBe(160000)
        ->and(cfDay($forecast, cfToday($user)->addDays(5)->toDateString()))->toBe([
            'date' => cfToday($user)->addDays(5)->toDateString(),
            'income_minor' => 0,
            'required_minor' => 100000,
            'balance_minor' => -160000,
            'shortfall' => true,
        ])
        ->and(cfDay($forecast, cfToday($user)->addDays(10)->toDateString())['balance_minor'])->toBe(140000)
        ->and($forecast['minimum_balance_minor'])->toBe(-160000);
});

test('payday before due date stays feasible', function () {
    $user = User::factory()->create();
    cfPromise($user, 'Supplier', '800.00', cfToday($user)->addDays(10)->toDateString());
    $period = cfBudget($user, '3000.00', '500.00', '100.00');
    cfIncome($user, $period, cfToday($user)->addDays(2)->toDateString(), '3000.00');

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 200000]));

    expect($forecast['feasible'])->toBeTrue()
        ->and($forecast['first_shortfall_on'])->toBeNull()
        ->and($forecast['shortfall_dates'])->toBe([])
        ->and($forecast['minimum_balance_minor'])->toBe(140000);
});

test('protected essentials without income are infeasible from the first day', function () {
    $user = User::factory()->create();
    $period = cfBudget($user, '0', '100.00', '0');

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period);

    expect($forecast['feasible'])->toBeFalse()
        ->and($forecast['first_shortfall_on'])->toBe(cfToday($user)->toDateString())
        ->and($forecast['minimum_balance_minor'])->toBe(-10000)
        ->and($forecast['assumptions'])->toContain('plans.assumption_no_dated_income');
});

test('starting cash covers dated commitments exactly', function () {
    $user = User::factory()->create();
    cfPromise($user, 'Clinic', '250.00', cfToday($user)->addDays(3)->toDateString());
    $period = cfBudget($user);

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 25000]));

    expect($forecast['feasible'])->toBeTrue()
        ->and($forecast['minimum_balance_minor'])->toBe(0);
});

test('undated balances stay out of daily requirements', function () {
    $user = User::factory()->create();
    cfPromise($user, 'Friend', '400.00', null);
    $period = cfBudget($user);

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 10000]));

    expect($forecast['undated_commitments_minor'])->toBe(40000)
        ->and($forecast['undated_shortfall_minor'])->toBe(30000)
        ->and($forecast['feasible'])->toBeFalse()
        ->and($forecast['total_required_minor'])->toBe(0)
        ->and($forecast['assumptions'])->toContain('plans.assumption_undated_not_dated')
        ->and($forecast['assumptions'])->not->toContain('plans.assumption_undated_excluded');
});

test('paused and disputed obligations are listed separately and never required', function () {
    $user = User::factory()->create();
    [, $paused] = cfPromise($user, 'Paused lender', '300.00', cfToday($user)->addDays(2)->toDateString());
    [, $disputed] = cfPromise($user, 'Disputed lender', '200.00', cfToday($user)->addDays(2)->toDateString());
    app(PauseObligation::class)->handle($user, $paused);
    app(DisputeObligation::class)->handle($user, $disputed);
    $period = cfBudget($user);

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period);

    expect($forecast['paused_minor'])->toBe(30000)
        ->and($forecast['disputed_minor'])->toBe(20000)
        ->and($forecast['total_required_minor'])->toBe(0)
        ->and($forecast['feasible'])->toBeTrue()
        ->and($forecast['assumptions'])->toContain('plans.assumption_paused_disputed_excluded');
});

test('expected receivables are excluded by default and opt-in only when dated', function () {
    $user = User::factory()->create();
    cfPromise($user, 'Borrower', '500.00', cfToday($user)->addDays(4)->toDateString(), Direction::Receivable);
    cfPromise($user, 'Lender', '500.00', cfToday($user)->addDays(4)->toDateString());
    $period = cfBudget($user);

    $excluded = app(CashFlowForecast::class)->forPeriod($user, $period);
    $included = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['includeExpectedReceipts' => true]));

    expect($excluded['expected_receivables_minor'])->toBe(50000)
        ->and($excluded['included_receipts_minor'])->toBe(0)
        ->and($excluded['feasible'])->toBeFalse()
        ->and($included['included_receipts_minor'])->toBe(50000)
        ->and($included['feasible'])->toBeTrue()
        ->and($excluded['assumptions'])->toContain('plans.assumption_receipts_excluded')
        ->and($included['assumptions'])->toContain('plans.assumption_receipts_included');
});

test('proposed movements are never treated as spendable receipts', function () {
    $user = User::factory()->create();
    [, $obligation] = cfPromise($user, 'Borrower', '500.00', cfToday($user)->addDays(4)->toDateString(), Direction::Receivable);
    MoneyMovement::factory()->proposed()->create([
        'obligation_id' => $obligation->getKey(),
        'entry' => MoneyEntry::Collection,
        'amount_minor' => 50000,
        'currency' => 'MYR',
        'recorded_by' => $user->getKey(),
    ]);
    $period = cfBudget($user);

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['includeExpectedReceipts' => true]));

    expect($forecast['proposed_receivables_minor'])->toBe(50000)
        ->and($forecast['included_receipts_minor'])->toBe(0);
});

test('other currencies are listed without conversion', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'USD lender',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'dueOn' => cfToday($user)->addDays(2)->toDateString(),
    ], 'USD'));
    $record->obligations->firstOrFail();
    $period = cfBudget($user);

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period);

    expect($forecast['other_currency_commitments'])->toBe(['USD' => 10000])
        ->and($forecast['total_required_minor'])->toBe(0)
        ->and($forecast['assumptions'])->toContain('plans.assumption_other_currencies_excluded');
});

test('instalments are required on their own due dates with arrears due immediately', function () {
    $user = User::factory()->create();
    [, $obligation] = cfPromise($user, 'Scheduled lender', '100.00', cfToday($user)->addDays(90)->toDateString());
    $obligation->instalments()->createMany([
        ['sequence' => 1, 'due_on' => cfToday($user)->subDay(), 'amount_minor' => 2000, 'currency' => 'MYR', 'paid_minor' => 0],
        ['sequence' => 2, 'due_on' => cfToday($user)->addDays(5), 'amount_minor' => 1500, 'currency' => 'MYR', 'paid_minor' => 0],
        ['sequence' => 3, 'due_on' => cfToday($user)->addDays(45), 'amount_minor' => 6500, 'currency' => 'MYR', 'paid_minor' => 0],
    ]);
    $period = cfBudget($user);

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 10000]));

    expect(cfDay($forecast, cfToday($user)->toDateString())['required_minor'])->toBe(2000)
        ->and(cfDay($forecast, cfToday($user)->addDays(5)->toDateString())['required_minor'])->toBe(1500)
        ->and($forecast['beyond_horizon_minor'])->toBe(6500)
        ->and($forecast['feasible'])->toBeTrue();
});

test('forecasts are deterministic across repeated runs', function () {
    $user = User::factory()->create();
    cfPromise($user, 'First', '123.45', cfToday($user)->addDays(3)->toDateString());
    cfPromise($user, 'Second', '67.89', cfToday($user)->addDays(7)->toDateString());
    $period = cfBudget($user, '1000.00', '111.11', '22.22');
    cfIncome($user, $period, cfToday($user)->addDays(1)->toDateString(), '500.00');
    cfIncome($user, $period, cfToday($user)->addDays(9)->toDateString(), '500.00');

    $options = CashFlowOptions::fromInput(['startingCashMinor' => 1000, 'incomeReductionBps' => 1500]);
    $first = app(CashFlowForecast::class)->forPeriod($user, $period, $options);
    $second = app(CashFlowForecast::class)->forPeriod($user, $period, $options);

    expect($second)->toBe($first);
});

test('income reduction scales events with exact integer math', function () {
    $user = User::factory()->create();
    $period = cfBudget($user);
    cfIncome($user, $period, cfToday($user)->addDays(1)->toDateString(), '100.01');

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['incomeReductionBps' => 1500]));

    // 10001 * 8500 / 10000 = 8500 (floor).
    expect($forecast['total_income_minor'])->toBe(8500)
        ->and($forecast['assumptions'])->toContain('plans.assumption_reduced_income');
});

test('extra income is available from the first forecast day', function () {
    $user = User::factory()->create();
    cfPromise($user, 'Lender', '300.00', cfToday($user)->toDateString());
    $period = cfBudget($user);

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['extraIncomeMinor' => 30000]));

    expect($forecast['feasible'])->toBeTrue()
        ->and(cfDay($forecast, cfToday($user)->toDateString())['income_minor'])->toBe(30000)
        ->and($forecast['assumptions'])->toContain('plans.assumption_extra_income');
});

test('horizon is bounded and periods that ended forecast nothing', function () {
    $user = User::factory()->create();
    $period = cfBudget($user);

    expect(fn () => CashFlowOptions::fromInput(['horizonDays' => 367]))->toThrow(InvalidArgumentException::class);

    $bounded = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['horizonDays' => 7]));

    expect($bounded['days'])->toHaveCount(7);

    $profile = $user->financialProfiles()->firstOrFail();
    $past = app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => cfToday($user)->subDays(60)->toDateString(),
        'endsOn' => cfToday($user)->subDays(30)->toDateString(),
        'income' => '1000',
        'essentials' => '0',
        'reserve' => '0',
        'currency' => 'MYR',
    ]));
    $ended = app(CashFlowForecast::class)->forPeriod($user, $past);

    expect($ended['days'])->toBe([])
        ->and($ended['assumptions'])->toContain('plans.assumption_period_ended');
});
