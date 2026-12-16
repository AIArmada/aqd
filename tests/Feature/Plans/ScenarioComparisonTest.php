<?php

use App\Features\Aqd\Actions\Data\AddBudgetIncomeData;
use App\Features\Aqd\Actions\Data\CreateBudgetPeriodData;
use App\Features\Aqd\Actions\Data\CreateRecordData;
use App\Features\Aqd\Actions\Plans\AddBudgetIncome;
use App\Features\Aqd\Actions\Plans\CreateBudgetPeriod;
use App\Features\Aqd\Actions\Records\CreateRecord;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Enums\PlanStrategy;
use App\Features\Aqd\Domain\Planning\CashFlowOptions;
use App\Features\Aqd\Domain\Queries\ScenarioComparison;
use App\Features\Aqd\Models\BudgetPeriod;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\ObligationChargeTerm;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: Obligation} */
function scRecord(User $user, string $party, string $amount, string $dueOn, Direction $direction = Direction::Payable): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => $party,
        'direction' => $direction->value,
        'amount' => $amount,
        'dueOn' => $dueOn,
    ], 'MYR'));

    return [$record, $record->obligations->firstOrFail()];
}

function scToday(User $user): CarbonImmutable
{
    return CarbonImmutable::today($user->financialProfiles()->firstOrFail()->timezone);
}

function scBudget(User $user): BudgetPeriod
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

function scStrategy(array $comparison, PlanStrategy $strategy): array
{
    foreach ($comparison['strategies'] as $row) {
        if ($row['strategy'] === $strategy->value) {
            return $row;
        }
    }

    throw new RuntimeException('Missing strategy '.$strategy->value);
}

function scVariant(array $comparison, string $key): array
{
    foreach ($comparison['variants'] as $variant) {
        if ($variant['key'] === $key) {
            return $variant;
        }
    }

    throw new RuntimeException('Missing variant '.$key);
}

test('payoff orders follow the canonical strategy ordering', function () {
    $user = User::factory()->create();
    $today = scToday($user);
    [, $dueSoon] = scRecord($user, 'Due soon', '100.00', $today->addDay()->toDateString());
    [, $small] = scRecord($user, 'Small', '20.00', $today->addDays(5)->toDateString());
    [, $daily] = scRecord($user, 'Daily rate', '80.00', $today->addDays(10)->toDateString());
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $daily->getKey(),
        'kind' => 'interest',
        'basis' => 'reducing_simple',
        'period' => 'daily',
        'rate' => '0.00100000',
    ]);
    $period = scBudget($user);

    $comparison = app(ScenarioComparison::class)->forPeriod($user, $period, CashFlowOptions::defaults());

    expect(scStrategy($comparison, PlanStrategy::DueDate)['payoff_order'][0]['obligation_id'])->toBe($dueSoon->getKey())
        ->and(scStrategy($comparison, PlanStrategy::Snowball)['payoff_order'][0]['obligation_id'])->toBe($small->getKey())
        ->and(scStrategy($comparison, PlanStrategy::Avalanche)['payoff_order'][0]['obligation_id'])->toBe($daily->getKey());
});

test('strategy horizons reuse the obligation-free projection', function () {
    $user = User::factory()->create();
    $today = scToday($user);
    scRecord($user, 'Lender', '600.00', $today->addDay()->toDateString());
    $period = scBudget($user);

    $comparison = app(ScenarioComparison::class)->forPeriod($user, $period, CashFlowOptions::defaults());
    $dueDate = scStrategy($comparison, PlanStrategy::DueDate);

    expect($dueDate['months_to_free'])->toBe(1)
        ->and($dueDate['total_estimated_charges_minor'])->toBe(0);
});

test('what-if variants compare income changes deterministically', function () {
    $user = User::factory()->create();
    $today = scToday($user);
    scRecord($user, 'Lender', '500.00', $today->addDays(4)->toDateString());
    $period = scBudget($user);
    app(AddBudgetIncome::class)->handle($user, $period, AddBudgetIncomeData::fromInput([
        'occurredOn' => $today->addDays(6)->toDateString(),
        'amount' => '400.00',
        'label' => 'Salary',
    ], 'MYR'));

    $baseOptions = CashFlowOptions::fromInput(['startingCashMinor' => 30000]);
    $comparison = app(ScenarioComparison::class)->forPeriod($user, $period, $baseOptions, 80000, 5000);

    $base = scVariant($comparison, 'base');
    $extra = scVariant($comparison, 'with_extra_income');
    $reduced = scVariant($comparison, 'with_reduced_income');
    $receipts = scVariant($comparison, 'with_receipts');

    expect($base['feasible'])->toBeFalse()
        ->and($extra['feasible'])->toBeTrue()
        ->and($extra['total_income_minor'])->toBe(120000)
        ->and($reduced['total_income_minor'])->toBe(20000)
        ->and($reduced['feasible'])->toBeFalse()
        ->and($receipts['feasible'])->toBeFalse()
        ->and($comparison)->toBe(app(ScenarioComparison::class)->forPeriod($user, $period, $baseOptions, 80000, 5000));
});

test('expected receipts flip feasibility only when explicitly modelled', function () {
    $user = User::factory()->create();
    $today = scToday($user);
    scRecord($user, 'Borrower', '500.00', $today->addDays(2)->toDateString(), Direction::Receivable);
    scRecord($user, 'Lender', '400.00', $today->addDays(3)->toDateString());
    $period = scBudget($user);

    $comparison = app(ScenarioComparison::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 30000]));

    expect(scVariant($comparison, 'base')['feasible'])->toBeFalse()
        ->and(scVariant($comparison, 'with_receipts')['feasible'])->toBeTrue();
});
