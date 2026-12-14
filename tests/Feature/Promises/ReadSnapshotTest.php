<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Exports\ReadSnapshot;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Queries\ProfileExport;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Events\QueryExecuted;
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

test('an export rejects concurrent disclosure revocation after reading a consistent snapshot', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(), 'user_id' => $viewer->getKey(),
        'role' => MemberRole::Editor, 'accepted_at' => now(),
    ]);
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Concurrent disclosure', 'amount' => '10.00',
        'direction' => Direction::Payable->value, 'visibility' => RecordVisibility::Shared->value,
    ], 'MYR'));
    config(['database.connections.snapshot_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('snapshot_writer');
    $revoked = false;
    DB::listen(function (QueryExecuted $query) use ($writer, $member, &$revoked): void {
        if ($revoked || $query->connectionName !== 'pgsql' || $query->connection->transactionLevel() === 0
            || ! str_contains($query->sql, 'from "records"')) {
            return;
        }

        $revoked = true;
        $writer->table('profile_members')->where('id', $member->getKey())->update(['revoked_at' => now()]);
    });

    try {
        expect(fn () => app(ProfileExport::class)->toJson($profile, $viewer))
            ->toThrow(RuntimeException::class, 'The visible export scope changed while generating the export.');
        expect($revoked)->toBeTrue()
            ->and($member->fresh()->revoked_at)->not->toBeNull()
            ->and($record->fresh())->not->toBeNull();
    } finally {
        DB::purge('snapshot_writer');
    }
});
