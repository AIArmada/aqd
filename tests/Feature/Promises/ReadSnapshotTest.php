<?php

use App\Features\PromiseTracker\Actions\Exports\ReadSnapshot;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

pest()->use(DatabaseMigrations::class);

test('read snapshots keep one committed financial view while another connection changes it', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $originalName = $profile->name;
    config(['database.connections.snapshot_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('snapshot_writer');

    try {
        $names = app(ReadSnapshot::class)->run(function () use ($profile, $writer): array {
            $before = FinancialProfile::query()->findOrFail($profile->getKey())->name;
            $writer->table('financial_profiles')->where('id', $profile->getKey())->update(['name' => 'Concurrent update']);
            $after = FinancialProfile::query()->findOrFail($profile->getKey())->name;

            return [$before, $after];
        });

        expect($names)->toBe([$originalName, $originalName])
            ->and($profile->fresh()->name)->toBe('Concurrent update')
            ->and(DB::transactionLevel())->toBe(0);
    } finally {
        DB::purge('snapshot_writer');
    }
});
