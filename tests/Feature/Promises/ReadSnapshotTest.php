<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Exports\ReadSnapshot;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\ProfileExport;
use App\Features\PromiseTracker\Domain\Queries\ProfileExportManifest;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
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

test('export manifest authorization rejects a combination that was never simultaneously visible', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(), 'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer, 'accepted_at' => now(),
    ]);
    $record = Record::factory()->create([
        'profile_id' => $profile->getKey(), 'created_by' => $owner->getKey(),
        'visibility' => RecordVisibility::Shared,
    ]);
    $party = Party::factory()->create([
        'profile_id' => $profile->getKey(), 'private_owner_id' => $owner->getKey(),
    ]);
    $manifest = new ProfileExportManifest($profile->getKey(), $viewer->getKey(), [$record->getKey()], [], [], [$party->getKey()]);
    config(['database.connections.snapshot_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('snapshot_writer');
    $switched = false;
    DB::listen(function (QueryExecuted $query) use ($writer, $record, $party, &$switched): void {
        if ($switched || $query->connectionName !== 'pgsql'
            || ! str_contains($query->sql, 'from "records"') || ! str_contains($query->sql, 'count(*)')) {
            return;
        }

        $switched = true;
        $writer->transaction(function () use ($writer, $record, $party): void {
            $writer->table('records')->where('id', $record->getKey())->update(['visibility' => RecordVisibility::Private->value]);
            $writer->table('parties')->where('id', $party->getKey())->update(['private_owner_id' => null]);
        });
    });

    try {
        expect(app(ProfileExport::class)->manifestVisible($profile, $viewer, $manifest))->toBeFalse()
            ->and($switched)->toBeTrue()
            ->and($record->fresh()->visibility)->toBe(RecordVisibility::Private)
            ->and($party->fresh()->private_owner_id)->toBeNull();
    } finally {
        DB::purge('snapshot_writer');
    }
});

test('public share rejects revocation committed while its financial snapshot was being read', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Revoked during reading',
        'amount' => '10.00',
        'direction' => Direction::Payable->value,
    ], 'MYR'));
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    config(['database.connections.snapshot_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('snapshot_writer');
    $revoked = false;

    DB::listen(function (QueryExecuted $query) use ($writer, $share, &$revoked): void {
        if ($revoked || $query->connectionName !== 'pgsql' || $query->connection->transactionLevel() === 0
            || ! str_contains($query->sql, 'from "records"')) {
            return;
        }

        $revoked = true;
        $writer->table('record_shares')->where('id', $share['share']->getKey())->update(['revoked_at' => now()]);
    });

    try {
        $this->get(route('shares.show', ['token' => $share['token']]))
            ->assertNotFound()
            ->assertDontSee('Revoked during reading');
        expect($revoked)->toBeTrue()
            ->and($share['share']->fresh()->revoked_at)->not->toBeNull();
    } finally {
        DB::purge('snapshot_writer');
    }
});

test('public share does not mix material terms and balances from different committed versions', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Original snapshot title',
        'amount' => '10.00',
        'direction' => Direction::Payable->value,
    ], 'MYR'));
    $movement = $record->obligations()->sole()->moneyMovements()->sole();
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    config(['database.connections.snapshot_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('snapshot_writer');
    $changed = false;

    DB::listen(function (QueryExecuted $query) use ($writer, $record, $movement, &$changed): void {
        if ($changed || $query->connectionName !== 'pgsql' || $query->connection->transactionLevel() === 0
            || ! str_contains($query->sql, 'from "records"')) {
            return;
        }

        $changed = true;
        $writer->transaction(function () use ($writer, $record, $movement): void {
            $writer->table('records')->where('id', $record->getKey())->update(['title' => 'Updated snapshot title']);
            $writer->table('money_movements')->where('id', $movement->getKey())->update(['amount_minor' => 2000]);
        });
    });

    try {
        $this->get(route('shares.show', ['token' => $share['token']]))
            ->assertOk()
            ->assertSee('Original snapshot title')
            ->assertDontSee('Updated snapshot title')
            ->assertSee(Money::display(1000, 'MYR'))
            ->assertDontSee(Money::display(2000, 'MYR'));
        expect($changed)->toBeTrue();

        $this->get(route('shares.show', ['token' => $share['token']]))
            ->assertOk()
            ->assertSee('Updated snapshot title')
            ->assertSee(Money::display(2000, 'MYR'));
    } finally {
        DB::purge('snapshot_writer');
    }
});
