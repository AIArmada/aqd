<?php

use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Obligations\GenerateOccurrences;
use App\Features\PromiseTracker\Actions\Obligations\MaterializeDueOccurrences;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Domain\Queries\CashFlowForecast;
use App\Features\PromiseTracker\Models\ActivityEntry;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ConfirmedMovementWriter;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

pest()->use(DatabaseMigrations::class);

/** @return array{0: Record, 1: Obligation} */
function rmRecurring(User $user, string $party, string $startOn, ?string $endOn, string $frequency = 'monthly', string $amount = '300.00'): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $party,
        'direction' => Direction::Payable->value,
        'amount' => $amount,
        'kind' => ObligationKind::Recurring->value,
        'recurrenceFrequency' => $frequency,
        'recurrenceInterval' => 1,
        'recurrenceAmount' => $amount,
        'recurrenceStartOn' => $startOn,
        'recurrenceEndOn' => $endOn,
    ], 'MYR'));

    return [$record, $record->obligations->firstOrFail()];
}

function rmToday(User $user): CarbonImmutable
{
    return CarbonImmutable::today($user->financialProfiles()->firstOrFail()->timezone);
}

function rmBudget(User $user, int $days = 40): BudgetPeriod
{
    $profile = $user->financialProfiles()->firstOrFail();
    $today = rmToday($user);

    return app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => $today->toDateString(),
        'endsOn' => $today->addDays($days)->toDateString(),
        'income' => '0',
        'essentials' => '0',
        'reserve' => '0',
        'currency' => 'MYR',
    ]));
}

test('scheduler discovery runs due materialization exactly once', function () {
    $user = User::factory()->create();
    [, $parent] = rmRecurring($user, 'Landlord', rmToday($user)->subDays(35)->toDateString(), rmToday($user)->addDays(40)->toDateString());

    expect(Artisan::all())->toHaveKey('occurrences:generate-due');
    Artisan::call('schedule:list');
    expect(Artisan::output())->toContain('occurrences:generate-due');

    $this->artisan('occurrences:generate-due')->assertExitCode(0);
    $this->artisan('occurrences:generate-due')->assertExitCode(0);

    $occurrences = $parent->occurrences()->orderBy('occurrence_sequence')->get();
    expect($occurrences)->toHaveCount(2)
        ->and($occurrences->pluck('occurrence_sequence')->all())->toBe([1, 2])
        ->and($parent->recurrence->fresh()->generated_through_sequence)->toBe(2);

    $activity = ActivityEntry::query()->where('action', 'obligation_added')
        ->where('after->generated_by', 'scheduler')->get();
    expect($activity)->toHaveCount(2)
        ->and($activity->every(static fn (ActivityEntry $entry): bool => $entry->actor_user_id === null))->toBeTrue();

    $opening = $occurrences[0]->moneyMovements()->sole();
    expect($opening->calculation['materialized_by'])->toBe('scheduler')
        ->and($opening->calculation['occurrence_sequence'])->toBe(1)
        ->and($opening->recorded_by)->toBeNull()
        ->and($opening->occurred_on->toDateString())->toBe(rmToday($user)->toDateString());

    $movementActivity = ActivityEntry::query()
        ->where('action', 'money_movement_recorded')
        ->where('subject_type', $opening->getMorphClass())
        ->where('subject_id', $opening->getKey())
        ->get();
    expect($movementActivity)->toHaveCount(1)
        ->and($movementActivity->every(static fn (ActivityEntry $entry): bool => $entry->actor_user_id === null))->toBeTrue();
});

test('system materialization is bounded and retries continue catch-up', function () {
    $user = User::factory()->create();
    [, $parent] = rmRecurring($user, 'Weekly landlord', rmToday($user)->subDays(900)->toDateString(), null, 'weekly', '10.00');

    $first = app(MaterializeDueOccurrences::class)->handle();
    $second = app(MaterializeDueOccurrences::class)->handle();

    expect($first['generated'])->toBe(120)
        ->and($second['generated'])->toBe(9)
        ->and($parent->occurrences()->count())->toBe(129)
        ->and($parent->recurrence->fresh()->generated_through_sequence)->toBe(129);
});

test('materialization respects profile timezone due dates', function () {
    $ahead = User::factory()->create();
    $ahead->financialProfiles()->firstOrFail()->forceFill(['timezone' => 'Pacific/Kiritimati'])->save();
    $aheadStart = CarbonImmutable::today('Pacific/Kiritimati')->toDateString();
    [, $aheadParent] = rmRecurring($ahead, 'Ahead landlord', $aheadStart, $aheadStart);

    $behind = User::factory()->create();
    $behind->financialProfiles()->firstOrFail()->forceFill(['timezone' => 'Etc/GMT+12'])->save();
    $behindStart = CarbonImmutable::today('Etc/GMT+12')->addDay()->toDateString();
    [, $behindParent] = rmRecurring($behind, 'Behind landlord', $behindStart, $behindStart);

    app(MaterializeDueOccurrences::class)->handle();

    expect($aheadParent->occurrences()->count())->toBe(1)
        ->and($behindParent->occurrences()->count())->toBe(0);
});

test('materialization skips paused settled archived and ended schedules under lock recheck', function () {
    $user = User::factory()->create();
    $today = rmToday($user);
    [, $paused] = rmRecurring($user, 'Paused landlord', $today->subDays(10)->toDateString(), null);
    $paused->forceFill(['status' => ObligationStatus::Paused])->save();
    [$archivedRecord, $archived] = rmRecurring($user, 'Archived landlord', $today->subDays(10)->toDateString(), null);
    $archivedRecord->forceFill(['is_archived' => true])->save();
    [, $settled] = rmRecurring($user, 'Settled landlord', $today->subDays(10)->toDateString(), null);
    $settled->forceFill(['status' => ObligationStatus::Settled])->save();

    $result = app(MaterializeDueOccurrences::class)->handle();

    expect($result['generated'])->toBe(0)
        ->and($paused->occurrences()->count())->toBe(0)
        ->and($archived->occurrences()->count())->toBe(0)
        ->and($settled->occurrences()->count())->toBe(0)
        ->and(app(GenerateOccurrences::class)->handleSystem($paused->fresh()))->toBe([]);
});

test('a failed schedule rolls back alone and does not block other tenants', function () {
    $broken = User::factory()->create();
    [, $brokenParent] = rmRecurring($broken, 'Broken landlord', rmToday($broken)->subDays(10)->toDateString(), null);
    $brokenParent->recurrence->forceFill(['occurrence_amount_minor' => 0])->save();

    $healthy = User::factory()->create();
    [, $healthyParent] = rmRecurring($healthy, 'Healthy landlord', rmToday($healthy)->subDays(10)->toDateString(), null);

    $result = app(MaterializeDueOccurrences::class)->handle();

    expect($result['skipped'])->toBe(1)
        ->and($result['generated'])->toBe(1)
        ->and($brokenParent->occurrences()->count())->toBe(0)
        ->and($healthyParent->occurrences()->count())->toBe(1);

    $this->artisan('occurrences:generate-due')->assertExitCode(1);
    expect($brokenParent->occurrences()->count())->toBe(0);
});

test('materialization waits for the workspace lock and then runs exactly once', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    [$record, $parent] = rmRecurring($user, 'Locked landlord', rmToday($user)->subDays(10)->toDateString(), null);

    config(['database.connections.record_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('record_writer');

    try {
        $writer->transaction(function () use ($writer, $record, $parent): void {
            $writer->table('records')->where('id', $record->getKey())->lock('for update')->first();

            try {
                DB::transaction(function () use ($parent): void {
                    DB::statement("SET LOCAL lock_timeout = '200ms'");
                    app(GenerateOccurrences::class)->handleSystem($parent);
                });
                $this->fail('Workspace lock was bypassed by system materialization');
            } catch (QueryException $exception) {
                expect((string) $exception->getCode())->toBe('55P03');
            }
        });
    } finally {
        DB::purge('record_writer');
    }

    expect(app(GenerateOccurrences::class)->handleSystem($parent->fresh()))->toHaveCount(1)
        ->and(app(GenerateOccurrences::class)->handleSystem($parent->fresh()))->toBe([]);
});

test('system writer path is narrowly limited to scheduler occurrence openings', function () {
    $user = User::factory()->create();
    [$record, $parent] = rmRecurring($user, 'Narrow landlord', rmToday($user)->toDateString(), rmToday($user)->toDateString());
    $occurrences = app(GenerateOccurrences::class)->handleSystem($parent);
    $child = $occurrences[0];
    $writer = app(ConfirmedMovementWriter::class);
    $data = RecordMovementData::confirmed(
        100, 'MYR', MoneyEntry::Advance, rmToday($user)->toDateString(), null,
        ['materialized_by' => 'scheduler'],
    );

    expect(fn () => DB::transaction(static fn () => $writer->handleSystem($child, $data)))->toThrow(LogicException::class)
        ->and(fn () => DB::transaction(static fn () => $writer->handleSystem($parent, RecordMovementData::confirmed(
            100, 'MYR', MoneyEntry::OpeningBalance, rmToday($user)->toDateString(), null,
            ['materialized_by' => 'scheduler'],
        ))))->toThrow(LogicException::class)
        ->and($child->moneyMovements()->count())->toBe(1)
        ->and($record->obligations()->whereKey($parent->getKey())->firstOrFail()->moneyMovements()->count())->toBe(0);
});

test('materialized occurrences keep forecast totals without double counting', function () {
    $user = User::factory()->create();
    [, $parent] = rmRecurring($user, 'Parity landlord', rmToday($user)->subDays(35)->toDateString(), rmToday($user)->addDays(40)->toDateString());
    $period = rmBudget($user, 40);
    $forecast = app(CashFlowForecast::class);

    $before = $forecast->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 100000]));
    app(MaterializeDueOccurrences::class)->handle();
    $after = $forecast->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 100000]));

    expect($before['contractual_minimums_minor'])->toBe(90000)
        ->and($before['recurring_commitments_minor'])->toBe(90000)
        ->and($after['contractual_minimums_minor'])->toBe(90000)
        ->and($after['recurring_commitments_minor'])->toBe(30000);
});
