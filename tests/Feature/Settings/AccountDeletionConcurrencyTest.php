<?php

use App\Features\PromiseTracker\Actions\Auth\DeleteUserAccount;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Queries\AccountDeletionReadiness;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

pest()->use(DatabaseMigrations::class);

test('locked deletion readiness protects the owned record party and obligation graph until transaction completion', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Deletion lock boundary',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $party = $profile->parties()->sole();
    $obligation = $record->obligations()->sole();
    config(['database.connections.deletion_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('deletion_writer');

    try {
        DB::transaction(function () use ($user, $profile, $record, $party, $obligation, $writer): void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            expect(app(AccountDeletionReadiness::class)->blockers($user, lockAffectedProfiles: true))->toBe([]);

            foreach ([
                'financial_profiles' => $profile->getKey(),
                'records' => $record->getKey(),
                'parties' => $party->getKey(),
                'obligations' => $obligation->getKey(),
            ] as $table => $id) {
                try {
                    $writer->transaction(fn () => $writer->table($table)->where('id', $id)->lock('for update nowait')->first());
                    $this->fail('Deletion did not protect '.$table);
                } catch (QueryException $exception) {
                    expect((string) $exception->getCode())->toBe('55P03');
                }
            }
        });

        $writer->table('records')->where('id', $record->getKey())->update(['visibility' => RecordVisibility::Shared->value]);
        expect(fn () => app(DeleteUserAccount::class)->handle($user))->toThrow(ValidationException::class);
        expect($user->fresh())->not->toBeNull()
            ->and($record->fresh()->visibility)->toBe(RecordVisibility::Shared)
            ->and($obligation->fresh())->not->toBeNull();
    } finally {
        DB::purge('deletion_writer');
    }
});

test('deletion readiness also locks workspaces where the account has active membership', function () {
    $user = User::factory()->create();
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::factory()->create([
        'profile_id' => $profile->getKey(),
        'user_id' => $user->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    config(['database.connections.deletion_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('deletion_writer');

    try {
        DB::transaction(function () use ($user, $profile, $writer): void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            expect(app(AccountDeletionReadiness::class)->blockers($user, lockAffectedProfiles: true))->toBe([]);

            try {
                $writer->transaction(fn () => $writer->table('financial_profiles')->where('id', $profile->getKey())->lock('for update nowait')->first());
                $this->fail('Deletion did not protect the external workspace.');
            } catch (QueryException $exception) {
                expect((string) $exception->getCode())->toBe('55P03');
            }
        });

        app(DeleteUserAccount::class)->handle($user);
        expect($user->fresh())->toBeNull()
            ->and($profile->fresh())->not->toBeNull();
    } finally {
        DB::purge('deletion_writer');
    }
});
