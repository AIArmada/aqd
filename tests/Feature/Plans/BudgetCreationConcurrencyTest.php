<?php

use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

pest()->use(DatabaseMigrations::class);

test('budget creation serializes with workspace mutations before inserting', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $data = CreateBudgetPeriodData::fromInput([
        'startsOn' => today()->toDateString(),
        'endsOn' => today()->addDays(30)->toDateString(),
        'income' => '100.00',
        'essentials' => '0',
        'reserve' => '0',
        'currency' => 'MYR',
    ]);
    config(['database.connections.budget_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('budget_writer');

    try {
        $writer->transaction(function () use ($writer, $user, $profile, $data): void {
            $writer->table('financial_profiles')->where('id', $profile->getKey())->lock('for no key update')->first();

            try {
                DB::transaction(function () use ($user, $profile, $data): void {
                    DB::statement("SET LOCAL lock_timeout = '200ms'");
                    app(CreateBudgetPeriod::class)->handle($user, $profile, $data);
                });
                $this->fail('Budget creation did not serialize against the profile lock.');
            } catch (QueryException $exception) {
                expect((string) $exception->getCode())->toBe('55P03');
            }
        });

        expect($profile->budgetPeriods()->count())->toBe(0);

        $period = app(CreateBudgetPeriod::class)->handle($user, $profile, $data);

        expect($period->profile_id)->toBe($profile->getKey())
            ->and($period->capacity())->toBe(10000);
    } finally {
        DB::purge('budget_writer');
    }
});
