<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

pest()->use(DatabaseMigrations::class);

test('outstanding balances never cache uncommitted single or batch reads across rollback', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Balance snapshot',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations()->firstOrFail();
    $balances = app(OutstandingBalance::class);
    $id = (string) $obligation->getKey();
    expect(DB::transactionLevel())->toBe(0)
        ->and($balances->forObligation($obligation))->toBe(['MYR' => 10000]);

    expect(fn () => DB::transaction(function () use ($user, $obligation, $balances, $id): void {
        MoneyMovement::factory()->create([
            'obligation_id' => $obligation->getKey(),
            'entry' => MoneyEntry::Advance,
            'amount_minor' => 200,
            'currency' => 'MYR',
            'recorded_by' => $user->getKey(),
        ]);
        expect($balances->forObligations(collect([$obligation])))->toBe([$id => ['MYR' => 10200]]);
        expect($balances->forObligation($obligation))->toBe(['MYR' => 10200]);
        throw new RuntimeException('Rollback balance snapshot.');
    }))->toThrow(RuntimeException::class, 'Rollback balance snapshot.');

    expect($balances->forObligation($obligation))->toBe(['MYR' => 10000])
        ->and($balances->forObligations(collect([$obligation])))->toBe([$id => ['MYR' => 10000]]);

    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(
        300,
        'MYR',
        MoneyEntry::Advance,
        today($profile->timezone)->toDateString(),
    ));
    expect($balances->forObligation($obligation))->toBe(['MYR' => 10300]);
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
