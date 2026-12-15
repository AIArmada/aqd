<?php

use App\Features\PromiseTracker\Actions\Data\ActivateObligationData;
use App\Features\PromiseTracker\Actions\Data\AddBudgetIncomeData;
use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Actions\Money\ConfirmProposedMovement;
use App\Features\PromiseTracker\Actions\Money\GenerateCharges;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Money\VoidMovement;
use App\Features\PromiseTracker\Actions\Obligations\ActivateObligation;
use App\Features\PromiseTracker\Actions\Obligations\AddObligation;
use App\Features\PromiseTracker\Actions\Obligations\GenerateOccurrences;
use App\Features\PromiseTracker\Actions\Obligations\SetObligationShares;
use App\Features\PromiseTracker\Actions\Plans\AddBudgetIncome;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Actions\Plans\GeneratePlan;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStatus;
use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Domain\Queries\CashFlowForecast;
use App\Features\PromiseTracker\Domain\Queries\ChargeAccrualHistory;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\PartyExposure;
use App\Features\PromiseTracker\Domain\Queries\PreLendingAssessment;
use App\Features\PromiseTracker\Models\BudgetIncomeEvent;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: Obligation} */
function fiPromise(User $user, string $party, string $amount, ?string $dueOn = null, array $extra = [], string $currency = 'MYR'): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput(array_merge([
        'partyName' => $party,
        'direction' => Direction::Payable->value,
        'amount' => $amount,
        'dueOn' => $dueOn,
    ], $extra), $currency));

    return [$record, $record->obligations->firstOrFail()];
}

function fiToday(User $user): CarbonImmutable
{
    return CarbonImmutable::today($user->financialProfiles()->firstOrFail()->timezone);
}

function fiBudget(User $user, string $income = '0', string $essentials = '0', string $reserve = '0', int $days = 30): BudgetPeriod
{
    $profile = $user->financialProfiles()->firstOrFail();
    $today = fiToday($user);

    return app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => $today->toDateString(),
        'endsOn' => $today->addDays($days)->toDateString(),
        'income' => $income,
        'essentials' => $essentials,
        'reserve' => $reserve,
        'currency' => 'MYR',
    ]));
}

function fiParty(FinancialProfile $profile, string $name): Party
{
    return $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => $name,
        'status' => PartyStatus::Active,
    ]);
}

test('writer rejects cross-currency movements and accidental overpayment but records explicit overpayment', function () {
    $user = User::factory()->create();
    [, $obligation] = fiPromise($user, 'Lender', '100.00');
    $today = fiToday($user)->toDateString();
    $writer = app(RecordMoneyMovement::class);

    expect(fn () => $writer->handle($user, $obligation, RecordMovementData::confirmed(1000, 'USD', MoneyEntry::Payment, $today)))
        ->toThrow(ValidationException::class)
        ->and(fn () => $writer->handle($user, $obligation, RecordMovementData::settlement(10001, 'MYR', $today)))
        ->toThrow(ValidationException::class)
        ->and(fn () => $writer->handle($user, $obligation, RecordMovementData::confirmed(10001, 'MYR', MoneyEntry::Payment, $today)))
        ->toThrow(ValidationException::class)
        ->and(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe(['MYR' => 10000]);

    $movement = $writer->handle($user, $obligation, RecordMovementData::confirmed(11000, 'MYR', MoneyEntry::Payment, $today, allowOverpayment: true));

    expect($movement->calculation['allow_overpayment'])->toBeTrue()
        ->and(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe(['MYR' => -1000])
        ->and(fn () => $writer->handle($user, $obligation, RecordMovementData::settlement(100, 'MYR', $today)))
        ->not->toThrow(ValidationException::class);
});

test('confirmation rechecks currency and balance under the record lock', function () {
    $user = User::factory()->create();
    [, $obligation] = fiPromise($user, 'Lender', '100.00');
    $today = fiToday($user)->toDateString();
    $writer = app(RecordMoneyMovement::class);

    $foreign = MoneyMovement::factory()->proposed()->create([
        'obligation_id' => $obligation->getKey(),
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 1000,
        'currency' => 'USD',
        'occurred_on' => $today,
        'recorded_by' => $user->getKey(),
    ]);

    expect(fn () => app(ConfirmProposedMovement::class)->handle($user, $foreign))->toThrow(ValidationException::class)
        ->and($foreign->fresh()->status)->toBe(MovementStatus::Proposed);

    $proposedPayment = MoneyMovement::factory()->proposed()->create([
        'obligation_id' => $obligation->getKey(),
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 8000,
        'currency' => 'MYR',
        'occurred_on' => $today,
        'recorded_by' => $user->getKey(),
    ]);
    $writer->handle($user, $obligation, RecordMovementData::settlement(10000, 'MYR', $today));

    expect(fn () => app(ConfirmProposedMovement::class)->handle($user, $proposedPayment))->toThrow(ValidationException::class)
        ->and($proposedPayment->fresh()->status)->toBe(MovementStatus::Proposed)
        ->and(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe(['MYR' => 0]);
});

test('forecast counts beyond-horizon instalments exactly once and caps schedules at the balance', function () {
    $user = User::factory()->create();
    [, $obligation] = fiPromise($user, 'Scheduled', '100.00', fiToday($user)->addDays(90)->toDateString());
    $obligation->instalments()->createMany([
        ['sequence' => 1, 'due_on' => fiToday($user)->subDay()->toDateString(), 'amount_minor' => 2000, 'currency' => 'MYR', 'paid_minor' => 0],
        ['sequence' => 2, 'due_on' => fiToday($user)->addDays(5)->toDateString(), 'amount_minor' => 1500, 'currency' => 'MYR', 'paid_minor' => 0],
        ['sequence' => 3, 'due_on' => fiToday($user)->addDays(45)->toDateString(), 'amount_minor' => 6500, 'currency' => 'MYR', 'paid_minor' => 0],
        ['sequence' => 4, 'due_on' => fiToday($user)->addDays(50)->toDateString(), 'amount_minor' => 9000, 'currency' => 'MYR', 'paid_minor' => 0],
    ]);

    $forecast = app(CashFlowForecast::class)->forPeriod($user, fiBudget($user), CashFlowOptions::fromInput(['startingCashMinor' => 10000]));

    expect($forecast['beyond_horizon_minor'])->toBe(6500)
        ->and($forecast['undated_commitments_minor'])->toBe(0)
        ->and($forecast['contractual_minimums_minor'])->toBe(3500)
        ->and($forecast['feasible'])->toBeTrue();
});

test('forecast minimum balance and feasibility agree when income arrives on day one', function () {
    $user = User::factory()->create();
    $period = fiBudget($user, '0', '100.00', '0');
    app(AddBudgetIncome::class)->handle($user, $period, AddBudgetIncomeData::fromInput([
        'occurredOn' => fiToday($user)->toDateString(),
        'amount' => '100.00',
    ], 'MYR'));

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 5000]));

    expect($forecast['minimum_balance_minor'])->toBe(5000)
        ->and($forecast['feasible'])->toBeTrue()
        ->and($forecast['ending_balance_minor'])->toBe(5000);
});

test('forecast never duplicates other-currency instalments or balances', function () {
    $user = User::factory()->create();
    [, $obligation] = fiPromise($user, 'Mixed ledger', '100.00', fiToday($user)->addDays(2)->toDateString());
    $obligation->instalments()->createMany([
        ['sequence' => 1, 'due_on' => fiToday($user)->addDays(2)->toDateString(), 'amount_minor' => 10000, 'currency' => 'USD', 'paid_minor' => 0],
    ]);
    $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::Advance,
        'amount_minor' => 5000,
        'currency' => 'USD',
        'occurred_on' => fiToday($user)->toDateString(),
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);

    $forecast = app(CashFlowForecast::class)->forPeriod($user, fiBudget($user));

    expect($forecast['other_currency_commitments'])->toBe(['USD' => 5000])
        ->and($forecast['contractual_minimums_minor'])->toBe(10000)
        ->and($forecast['undated_commitments_minor'])->toBe(0);
});

test('forecast integrates ungenerated recurrence without double-counting generated occurrences', function () {
    $user = User::factory()->create();
    $today = fiToday($user);
    [, $parent] = fiPromise($user, 'Landlord', '1200.00', null, [
        'kind' => ObligationKind::Recurring->value,
        'recurrenceFrequency' => 'monthly',
        'recurrenceInterval' => 1,
        'recurrenceAmount' => '300.00',
        'recurrenceStartOn' => $today->toDateString(),
        'recurrenceEndOn' => $today->addMonthsNoOverflow(2)->toDateString(),
    ]);
    $period = fiBudget($user, '0', '0', '0', 90);

    $before = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 100000]));

    expect($before['recurring_commitments_minor'])->toBe(90000)
        ->and($before['contractual_minimums_minor'])->toBe(90000)
        ->and($before['feasible'])->toBeTrue();

    app(GenerateOccurrences::class)->handle($user, $parent);
    $after = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 100000]));

    expect($after['recurring_commitments_minor'])->toBe(0)
        ->and($after['contractual_minimums_minor'])->toBe(90000)
        ->and($after['beyond_horizon_minor'])->toBe(0);
});

test('forecast separates unactivated guarantees and conditional amounts from payable commitments', function () {
    $user = User::factory()->create();
    $today = fiToday($user);
    [, $guarantee] = fiPromise($user, 'Guaranteed seller', '200.00', $today->addDays(2)->toDateString(), ['kind' => ObligationKind::Contingent->value]);
    [, $conditional] = fiPromise($user, 'Conditional seller', '150.00', $today->addDays(2)->toDateString(), [
        'kind' => ObligationKind::Conditional->value,
        'activationNote' => 'Activates on default.',
    ]);

    $period = fiBudget($user);
    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period);

    expect($forecast['contingent_exposure_minor'])->toBe(20000)
        ->and($forecast['conditional_exposure_minor'])->toBe(15000)
        ->and($forecast['contractual_minimums_minor'])->toBe(0)
        ->and($forecast['feasible'])->toBeTrue()
        ->and($forecast['assumptions'])->toContain('plans.assumption_contingent_excluded');

    app(ActivateObligation::class)->handle($user, $guarantee, ActivateObligationData::fromInput([]));
    $activated = app(CashFlowForecast::class)->forPeriod($user, $period);

    expect($activated['contingent_exposure_minor'])->toBe(0)
        ->and($activated['contractual_minimums_minor'])->toBe(20000)
        ->and($conditional->fresh()->isActive())->toBeFalse();
});

test('forecast income reduction uses exact bounded arithmetic at the integer limit', function () {
    $user = User::factory()->create();
    $period = fiBudget($user);
    BudgetIncomeEvent::factory()->create([
        'budget_period_id' => $period->getKey(),
        'occurred_on' => fiToday($user)->addDay()->toDateString(),
        'amount_minor' => PHP_INT_MAX,
        'currency' => 'MYR',
        'label' => 'Limit',
    ]);

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['incomeReductionBps' => 1500]));

    expect($forecast['total_income_minor'])->toBe((int) bcdiv(bcmul((string) PHP_INT_MAX, '8500', 0), '10000', 0));
});

test('pre-lending counts only commitments due within the horizon and separates guarantees', function () {
    $user = User::factory()->create();
    $today = fiToday($user);
    fiPromise($user, 'Future lender', '400.00', $today->addDays(20)->toDateString());
    fiPromise($user, 'Undated lender', '100.00', null);
    fiPromise($user, 'Guaranteed seller', '250.00', $today->addDay()->toDateString(), ['kind' => ObligationKind::Contingent->value]);
    $period = fiBudget($user, '2000', '500', '100');

    $short = app(PreLendingAssessment::class)->assess($user, $period, 10000000, 10000, 7);
    $long = app(PreLendingAssessment::class)->assess($user, $period, 10000000, 10000, 30);

    expect($short['exposure_minor'])->toBe(10000)
        ->and($short['beyond_horizon_minor'])->toBe(40000)
        ->and($short['contingent_exposure_minor'])->toBe(25000)
        ->and($long['exposure_minor'])->toBe(50000)
        ->and($long['beyond_horizon_minor'])->toBe(0)
        ->and($short['assumptions'])->toContain('plans.prelending_assumption_horizon');
});

test('pre-lending concentration is exact at the integer limit', function () {
    $user = User::factory()->create();
    $period = fiBudget($user, '0', '500', '0');

    $assessment = app(PreLendingAssessment::class)->assess($user, $period, PHP_INT_MAX, PHP_INT_MAX, 30);

    expect($assessment['concentration_bps'])->toBe(10000)
        ->and($assessment['verdict'])->toBe('plans.prelending_insufficient');
});

test('percentage share exposures keep an immutable baseline when another party pays', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $amir = fiParty($profile, 'FiAmir');
    $bala = fiParty($profile, 'FiBala');
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyId' => $amir->getKey(),
        'partyName' => 'FiAmir',
        'direction' => Direction::Payable->value,
        'amount' => '100.01',
        'visibility' => 'shared',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();

    app(SetObligationShares::class)->handle($user, $obligation, SetObligationSharesData::fromInput([
        'shares' => [
            ['partyId' => (string) $amir->getKey(), 'shareBps' => 5000],
            ['partyId' => (string) $bala->getKey(), 'shareBps' => 5000],
        ],
    ]));
    $baselines = $obligation->shares()->pluck('baseline_minor', 'party_id')->map(static fn ($value): int => (int) $value)->all();
    expect(array_sum($baselines))->toBe(10001);

    $balaBaseline = $baselines[(string) $bala->getKey()];
    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement(intdiv($balaBaseline, 2), 'MYR', fiToday($user)->toDateString())->withAttributedParty((string) $bala->getKey()));

    $exposure = app(PartyExposure::class);
    expect($exposure->forParty($amir, $user)['to_pay'])->toBe(['MYR' => $baselines[(string) $amir->getKey()]])
        ->and($exposure->forParty($bala, $user)['to_pay'])->toBe(['MYR' => $balaBaseline - intdiv($balaBaseline, 2)]);

    $odd = $balaBaseline - intdiv($balaBaseline, 2);
    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement($odd, 'MYR', fiToday($user)->toDateString())->withAttributedParty((string) $bala->getKey()));

    expect($exposure->forParty($bala, $user)['to_pay'])->toBe([])
        ->and($exposure->forParty($amir, $user)['to_pay'])->toBe(['MYR' => $baselines[(string) $amir->getKey()]]);
});

test('recurrence occurrence share exposures stay independent across occurrences', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $today = fiToday($user);
    $amir = fiParty($profile, 'OccAmir');
    $bala = fiParty($profile, 'OccBala');
    [, $parent] = fiPromise($user, 'OccLandlord', '100.00', null, [
        'visibility' => 'shared',
        'kind' => ObligationKind::Recurring->value,
        'recurrenceFrequency' => 'monthly',
        'recurrenceInterval' => 1,
        'recurrenceAmount' => '100.00',
        'recurrenceStartOn' => $today->toDateString(),
        'recurrenceEndOn' => $today->addMonthsNoOverflow(1)->toDateString(),
    ]);
    $occurrences = app(GenerateOccurrences::class)->handle($user, $parent);
    foreach ($occurrences as $occurrence) {
        app(SetObligationShares::class)->handle($user, $occurrence, SetObligationSharesData::fromInput([
            'shares' => [
                ['partyId' => (string) $amir->getKey(), 'shareBps' => 5000],
                ['partyId' => (string) $bala->getKey(), 'shareBps' => 5000],
            ],
        ]));
    }

    app(RecordMoneyMovement::class)->handle($user, $occurrences[0], RecordMovementData::settlement(5000, 'MYR', $today->toDateString())->withAttributedParty((string) $bala->getKey()));

    $exposure = app(PartyExposure::class);
    expect($exposure->forParty($amir, $user)['to_pay'])->toBe(['MYR' => 10000])
        ->and($exposure->forParty($bala, $user)['to_pay'])->toBe(['MYR' => 5000]);
});

test('budget income and obligation creation replay under stable submission keys', function () {
    $user = User::factory()->create();
    $period = fiBudget($user);
    $incomeData = AddBudgetIncomeData::fromInput([
        'occurredOn' => fiToday($user)->toDateString(),
        'amount' => '42.00',
        'label' => 'Salary',
    ], 'MYR');

    $first = app(AddBudgetIncome::class)->handle($user, $period, $incomeData, 'income-key-1');
    $replay = app(AddBudgetIncome::class)->handle($user, $period, $incomeData, 'income-key-1');

    expect($replay->getKey())->toBe($first->getKey())
        ->and($period->incomeEvents()->count())->toBe(1)
        ->and(fn () => app(AddBudgetIncome::class)->handle($user, $period, AddBudgetIncomeData::fromInput([
            'occurredOn' => fiToday($user)->toDateString(),
            'amount' => '43.00',
        ], 'MYR'), 'income-key-1'))->toThrow(ValidationException::class);

    [, $unused] = fiPromise($user, 'Idempotent parts', '10.00');
    $record = $unused->record;
    $obligationData = AddObligationData::fromInput(['direction' => Direction::Payable->value, 'amount' => '5.00'], 'MYR');

    $firstObligation = app(AddObligation::class)->handle($user, $record, $obligationData, 'income-key-1');
    $replayedObligation = app(AddObligation::class)->handle($user, $record, $obligationData, 'income-key-1');

    expect($replayedObligation->getKey())->toBe($firstObligation->getKey())
        ->and($record->obligations()->count())->toBe(2);
});

test('charge frontier follows window_end and voiding a confirmed accrual does not duplicate it', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    [, $obligation] = fiPromise($user, 'Frontier lender', '100.00', '2026-01-31');
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
    ]);

    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::parse('2026-02-01'));
    $charge = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->sole();
    expect($charge->calculation['window_end'])->toBe('2026-02-01')
        ->and(app(ChargeAccrualHistory::class)->confirmedThrough($obligation, 'MYR'))->toBeNull();

    $charge->forceFill(['occurred_on' => '2026-01-15', 'status' => MovementStatus::Confirmed])->save();

    expect(app(ChargeAccrualHistory::class)->confirmedThrough($obligation, 'MYR')?->toDateString())->toBe('2026-02-01');

    app(VoidMovement::class)->handle($user, $charge->fresh(), VoidMovementData::fromInput(['reason' => 'Correction']));

    expect(app(ChargeAccrualHistory::class)->confirmedThrough($obligation, 'MYR'))->toBeNull();

    $generated = app(GenerateCharges::class)->forObligation($obligation->fresh(), CarbonImmutable::parse('2026-02-01'));

    expect($generated)->toBe(0)
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->count())->toBe(1)
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->sole()->status)->toBe(MovementStatus::Voided);
});

test('zero-amount accrual windows do not advance the charge frontier', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    [, $obligation] = fiPromise($user, 'Tiny principal', '0.01', null);
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    $terms = ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
    ]);

    $generated = app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::parse('2026-02-01'));

    expect($generated)->toBe(0)
        ->and($terms->fresh()->last_charge_on)->toBeNull()
        ->and($terms->fresh()->next_charge_on)->toBeNull();

    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(100000, 'MYR', MoneyEntry::Advance, '2026-01-01'));

    $regenerated = app(GenerateCharges::class)->forObligation($obligation->fresh(), CarbonImmutable::parse('2026-02-01'));

    expect($regenerated)->toBe(1)
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->sole()->calculation['window_start'])->toBe('2026-01-01');
});

test('plan generation reports infeasible when contractual minimums exceed capacity', function () {
    $user = User::factory()->create();
    fiPromise($user, 'Big due debt', '150.00', fiToday($user)->addDays(3)->toDateString());
    $period = fiBudget($user, '100.00');

    $plan = app(GeneratePlan::class)->handle($user, $period, PlanStrategy::DueDate);

    expect($plan->status)->toBe(PlanStatus::Infeasible)
        ->and($plan->allocations->sole()->planned_minor)->toBe(10000);
});
