<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

pest()->use(DatabaseMigrations::class);

/** @return array{0: Record, 1: Obligation} */
function bkPromise(User $user, string $party): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $party,
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));

    return [$record, $record->obligations->firstOrFail()];
}

test('concurrent cross-record postings serialize on the profile lock and reject the duplicate transaction', function () {
    $user = User::factory()->create();
    [$firstRecord, $first] = bkPromise($user, 'Concurrent first lender');
    [, $second] = bkPromise($user, 'Concurrent second lender');
    $profile = $firstRecord->profile;
    $today = CarbonImmutable::today($profile->timezone);
    $writer = app(RecordMoneyMovement::class);
    $payment = static fn (Obligation $obligation, CarbonImmutable $date): MoneyMovement => $writer->handle(
        $user,
        $obligation,
        RecordMovementData::confirmed(5000, 'MYR', MoneyEntry::Payment, $date->toDateString(), null, null, 'money_movement_recorded', 'CONCURRENT-REF-1'),
    );

    config(['database.connections.bank_lock_a' => config('database.connections.pgsql')]);
    $lockConnection = DB::connection('bank_lock_a');

    try {
        $lockConnection->beginTransaction();
        $lockConnection->table('financial_profiles')->where('id', $profile->getKey())->lock('for update')->first();

        try {
            DB::transaction(function () use ($payment, $first, $today): void {
                DB::statement("SET LOCAL lock_timeout = '200ms'");
                $payment($first, $today);
            });
            $this->fail('Same-profile lock was bypassed by a concurrent posting');
        } catch (QueryException $exception) {
            expect((string) $exception->getCode())->toBe('55P03');
        } finally {
            $lockConnection->rollBack();
        }

        $payment($first, $today);

        expect(fn () => $payment($second, $today))->toThrow(ValidationException::class);

        $distinct = $payment($second, $today->subDay());

        expect($distinct->amount_minor)->toBe(5000)
            ->and(app(OutstandingBalance::class)->forObligation($first->fresh()))->toBe(['MYR' => 5000])
            ->and(app(OutstandingBalance::class)->forObligation($second->fresh()))->toBe(['MYR' => 5000]);
    } finally {
        DB::purge('bank_lock_a');
    }
});
