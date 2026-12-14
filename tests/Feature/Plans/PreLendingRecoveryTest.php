<?php

use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Domain\Queries\PreLendingAssessment;
use App\Features\PromiseTracker\Domain\Queries\RecoveryAssessment;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: Obligation} */
function prPromise(User $user, string $party, string $amount, string $dueOn): array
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

function prToday(User $user): CarbonImmutable
{
    return CarbonImmutable::today($user->financialProfiles()->firstOrFail()->timezone);
}

function prBudget(User $user): BudgetPeriod
{
    $profile = $user->financialProfiles()->firstOrFail();
    $today = CarbonImmutable::today($profile->timezone);

    return app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => $today->toDateString(),
        'endsOn' => $today->addDays(30)->toDateString(),
        'income' => '2000',
        'essentials' => '500',
        'reserve' => '100',
        'currency' => 'MYR',
    ]));
}

test('pre-lending check protects essentials and reports buffer arithmetic', function () {
    $user = User::factory()->create();
    prPromise($user, 'Lender', '400.00', prToday($user)->addDays(5)->toDateString());
    $period = prBudget($user);

    $assessment = app(PreLendingAssessment::class)->assess($user, $period, 100000, 20000, 30);

    expect($assessment['protected_minor'])->toBe(60000)
        ->and($assessment['exposure_minor'])->toBe(40000)
        ->and($assessment['remaining_buffer_minor'])->toBe(20000)
        ->and($assessment['concentration_bps'])->toBe(3333)
        ->and($assessment['verdict'])->toBe('plans.prelending_buffer_ok')
        ->and($assessment['assumptions'])->toContain('plans.assumption_prelending_no_repayment');
});

test('pre-lending check rejects proposals that breach protected funds', function () {
    $user = User::factory()->create();
    $period = prBudget($user);

    $assessment = app(PreLendingAssessment::class)->assess($user, $period, 60000, 10000, 30);

    expect($assessment['remaining_buffer_minor'])->toBe(-10000)
        ->and($assessment['verdict'])->toBe('plans.prelending_insufficient');
});

test('pre-lending check flags concentrated exposure', function () {
    $user = User::factory()->create();
    prPromise($user, 'Lender', '100.00', prToday($user)->addDays(5)->toDateString());
    $period = prBudget($user);

    $assessment = app(PreLendingAssessment::class)->assess($user, $period, 200000, 100000, 30);

    expect($assessment['concentration_bps'])->toBe(9090)
        ->and($assessment['verdict'])->toBe('plans.prelending_concentrated');
});

test('recovery derives from infeasible forecasts with protected amounts intact', function () {
    $user = User::factory()->create();
    prPromise($user, 'Lender', '900.00', prToday($user)->addDays(5)->toDateString());
    $period = prBudget($user);

    $recovery = app(RecoveryAssessment::class)->forPeriod($user, $period);

    expect($recovery['in_recovery'])->toBeTrue()
        ->and($recovery['protected_minor'])->toBe(60000)
        ->and($recovery['required_minimums_minor'])->toBe(150000)
        ->and($recovery['shortfall_minor'])->toBe(150000)
        ->and($recovery['actions'])->toBe([
            'plans.recovery_action_talk_early',
            'plans.recovery_action_protect_essentials',
            'plans.recovery_action_seek_help',
        ]);

    $covered = app(RecoveryAssessment::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 200000]));

    expect($covered['in_recovery'])->toBeFalse()
        ->and($covered['actions'])->toBe([]);
});
