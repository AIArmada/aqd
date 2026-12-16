<?php

use App\Features\Aqd\Actions\Data\CreateBudgetPeriodData;
use App\Features\Aqd\Actions\Data\CreateRecordData;
use App\Features\Aqd\Actions\Data\RecordMovementData;
use App\Features\Aqd\Actions\Money\RecordMoneyMovement;
use App\Features\Aqd\Actions\Obligations\DisputeObligation;
use App\Features\Aqd\Actions\Plans\CreateBudgetPeriod;
use App\Features\Aqd\Actions\Records\CreateRecord;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Enums\MoneyEntry;
use App\Features\Aqd\Domain\Queries\PlanInsights;
use App\Features\Aqd\Models\BudgetPeriod;
use App\Features\Aqd\Models\MoneyMovement;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: Obligation} */
function paqd(User $user, string $party, string $amount, ?string $dueOn): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => $party,
        'direction' => Direction::Payable->value,
        'amount' => $amount,
        'dueOn' => $dueOn,
    ], 'MYR'));

    return [$record, $record->obligations->firstOrFail()];
}

function piToday(User $user): CarbonImmutable
{
    return CarbonImmutable::today($user->financialProfiles()->firstOrFail()->timezone);
}

function piBudget(User $user): BudgetPeriod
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

test('insights separate repaid principal from new debts and charges', function () {
    $user = User::factory()->create();
    $today = piToday($user);
    [, $obligation] = paqd($user, 'Lender', '500.00', $today->addDays(10)->toDateString());
    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement(15000, 'MYR', $today->toDateString()));
    MoneyMovement::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'entry' => MoneyEntry::Fee,
        'amount_minor' => 500,
        'currency' => 'MYR',
        'occurred_on' => $today->toDateString(),
        'recorded_by' => $user->getKey(),
    ]);
    $period = piBudget($user);

    $insights = app(PlanInsights::class)->forPeriod($user, $period);

    expect($insights['principal_paid_minor'])->toBe(15000)
        ->and($insights['new_debts_minor'])->toBe(50000)
        ->and($insights['charges_minor'])->toBe(500)
        ->and($insights['last_checked_on'])->toBe($today->toDateString());
});

test('insights surface upcoming payments with overdue flags', function () {
    $user = User::factory()->create();
    $today = piToday($user);
    [, $obligation] = paqd($user, 'Scheduled lender', '100.00', $today->addDays(90)->toDateString());
    $obligation->instalments()->create([
        'sequence' => 1, 'due_on' => $today->subDay(), 'amount_minor' => 2000, 'currency' => 'MYR', 'paid_minor' => 0,
    ]);
    paqd($user, 'Soon lender', '50.00', $today->addDays(2)->toDateString());
    $period = piBudget($user);

    $upcoming = app(PlanInsights::class)->forPeriod($user, $period)['upcoming'];

    expect($upcoming[0]['overdue'])->toBeTrue()
        ->and($upcoming[0]['amount_minor'])->toBe(2000)
        ->and($upcoming[1]['overdue'])->toBeFalse()
        ->and($upcoming[1]['amount_minor'])->toBe(5000);
});

test('insights count stale, proposed and disputed items separately', function () {
    $user = User::factory()->create();
    $today = piToday($user);
    $profile = $user->financialProfiles()->firstOrFail();
    $staleRecord = Record::factory()->create(['profile_id' => $profile->getKey(), 'created_by' => $user->getKey()]);
    Obligation::factory()->create(['record_id' => $staleRecord->getKey(), 'due_on' => $today->toDateString()]);
    [, $proposed] = paqd($user, 'Proposed lender', '60.00', $today->addDays(3)->toDateString());
    MoneyMovement::factory()->proposed()->create([
        'obligation_id' => $proposed->getKey(),
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 1000,
        'currency' => 'MYR',
        'recorded_by' => $user->getKey(),
    ]);
    [, $disputed] = paqd($user, 'Disputed lender', '70.00', $today->addDays(3)->toDateString());
    app(DisputeObligation::class)->handle($user, $disputed);
    $period = piBudget($user);

    $insights = app(PlanInsights::class)->forPeriod($user, $period);

    expect($insights['stale_count'])->toBe(1)
        ->and($insights['proposed_count'])->toBe(1)
        ->and($insights['disputed_count'])->toBe(1);
});
