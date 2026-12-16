<?php

use App\Features\Aqd\Actions\Continuity\DecryptHandoverPackage;
use App\Features\Aqd\Actions\Continuity\ExportEncryptedHandover;
use App\Features\Aqd\Actions\Data\ImportProfileExportData;
use App\Features\Aqd\Actions\Imports\ImportProfileExport;
use App\Features\Aqd\Domain\Queries\ProfileExport;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\HandoverPackageCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

test('canonical record routes exist and old promise route names are gone', function () {
    foreach (['records.index', 'records.create', 'records.show', 'help.support', 'api.v1.records.index', 'api.v1.records.store', 'api.v1.records.movements.store', 'profile.exports.csv', 'profile.exports.json', 'profile.exports.zip'] as $name) {
        expect(Route::has($name))->toBeTrue($name);
    }

    foreach (['promises.index', 'promises.create', 'promises.show', 'help.promise-support', 'api.v1.promises.index', 'api.v1.promises.store', 'api.v1.promises.movements.store'] as $name) {
        expect(Route::has($name))->toBeFalse($name);
    }
});

test('old branded web urls answer 404 while canonical record urls work', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    $this->actingAs($user)->get(route('records.index', $profile))->assertOk();

    foreach ([
        "/p/{$profile->getKey()}/promises",
        "/p/{$profile->getKey()}/promises/create",
        '/help/promise-support',
        "/p/{$profile->getKey()}/exports/promises.csv",
        "/p/{$profile->getKey()}/exports/promises.json",
        "/p/{$profile->getKey()}/exports/promises.zip",
    ] as $url) {
        $this->actingAs($user)->get($url)->assertNotFound($url);
    }
});

test('old branded api urls answer 404', function () {
    $this->getJson('/api/v1/promises')->assertNotFound();
    $this->postJson('/api/v1/promises', [])->assertNotFound();
});

test('canonical artisan commands exist and old branded commands are gone', function () {
    $commands = Artisan::all();

    expect($commands)->toHaveKeys(['obligations:resume-due-pauses', 'aqd:set-entitlement'])
        ->and($commands)->not->toHaveKeys(['promises:resume-due-pauses', 'promise:set-entitlement']);
});

test('application identity is aqd', function () {
    expect(config('app.name'))->toBe('aqd')
        ->and(config('session.cookie'))->toBe('aqd-session');

    $manifest = json_decode(File::get(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['name'])->toBe('aqd')
        ->and($manifest['short_name'])->toBe('aqd');
});

test('configuration surface is aqd with no ipromise reader', function () {
    expect(config('aqd.defaults.country'))->toBe('MY')
        ->and(config('aqd.defaults.currency'))->toBe('MYR')
        ->and(config('aqd.defaults.timezone'))->toBe('Asia/Kuala_Lumpur')
        ->and(config('ipromise'))->toBeNull()
        ->and(File::exists(config_path('aqd.php')))->toBeTrue()
        ->and(File::missing(config_path('ipromise.php')))->toBeTrue();
});

test('old branded files are gone and canonical files exist', function () {
    foreach (['lang/en/promises.php', 'lang/ms/promises.php', 'resources/views/help/promise-support.blade.php', 'app/Features/PromiseTracker', 'resources/views/livewire/promises', 'tests/Feature/Promises', 'docs/ipromise', 'public/images/promise-logo.png'] as $path) {
        expect(File::missing(base_path($path)))->toBeTrue($path);
    }

    foreach (['lang/en/records.php', 'lang/ms/records.php', 'resources/views/help/support.blade.php', 'app/Features/Aqd', 'public/images/aqd-logo.png'] as $path) {
        expect(File::exists(base_path($path)))->toBeTrue($path);
    }

    expect(glob(database_path('migrations/*promise*')))->toBeEmpty()
        ->and(glob(database_path('migrations/*ipromise*')))->toBeEmpty();
});

test('migrated schema carries no old product identifiers', function () {
    $migrations = DB::table('migrations')->pluck('migration')->all();

    foreach ($migrations as $migration) {
        expect($migration)->not->toMatch('/promise|ipromise/i');
    }

    expect($migrations)->toContain(
        '2026_09_06_151541_create_money_subjects_table',
        '2026_09_06_151544_create_money_movements_table',
        '2026_09_06_151546_create_activity_entries_table',
    );

    foreach (Schema::getTables() as $table) {
        $name = is_array($table) ? (string) ($table['name'] ?? '') : (string) $table;

        expect($name)->not->toMatch('/promise|ipromise/i');
    }

    foreach (['records', 'obligations'] as $table) {
        foreach (Schema::getColumns($table) as $column) {
            expect((string) $column['name'])->not->toMatch('/promise|ipromise/i');
        }
    }
});

test('old handover envelope and payload formats are rejected', function () {
    $crypto = app(HandoverPackageCrypto::class);
    $passphrase = 'correct horse battery staple';

    $envelope = json_decode($crypto->encrypt(
        (string) json_encode(['format' => 'aqd-handover-payload', 'version' => 1, 'records' => [], 'profile' => ['name' => 'P', 'base_currency' => 'MYR', 'timezone' => 'Asia/Kuala_Lumpur']], JSON_THROW_ON_ERROR),
        $passphrase,
    ), true, flags: JSON_THROW_ON_ERROR);
    $envelope['format'] = 'ipromise-handover';

    expect(fn () => $crypto->decrypt((string) json_encode($envelope, JSON_THROW_ON_ERROR), $passphrase))
        ->toThrow(InvalidArgumentException::class, 'This is not a valid aqd handover package.');

    $oldPayload = $crypto->encrypt(
        (string) json_encode(['format' => 'ipromise-handover-payload', 'version' => 1, 'records' => [], 'profile' => ['name' => 'P', 'base_currency' => 'MYR', 'timezone' => 'Asia/Kuala_Lumpur']], JSON_THROW_ON_ERROR),
        $passphrase,
    );

    expect(fn () => app(DecryptHandoverPackage::class)->handle($oldPayload, $passphrase))
        ->toThrow(InvalidArgumentException::class, 'This handover package payload is not recognized.');
});

test('canonical handover envelope marker and filename are aqd branded', function () {
    $crypto = app(HandoverPackageCrypto::class);
    $envelope = json_decode($crypto->encrypt(
        (string) json_encode(['format' => 'aqd-handover-payload', 'version' => 1], JSON_THROW_ON_ERROR),
        'correct horse battery staple',
    ), true, flags: JSON_THROW_ON_ERROR);

    expect($envelope['format'])->toBe('aqd-handover');

    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $result = app(ExportEncryptedHandover::class)->handle($user, $profile, 'correct horse battery staple');

    expect($result['filename'])->toStartWith('aqd-handover-')
        ->and($result['filename'])->toEndWith('.json');
});

test('profile export carries aqd format marker and unmarked restore payloads are rejected', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $payload = app(ProfileExport::class)->payload($profile, $user);

    expect($payload['format'])->toBe('aqd-profile-export')
        ->and($payload['version'])->toBe(3);

    $restore = function (array $data) use ($user): void {
        $zipPath = tempnam(sys_get_temp_dir(), 'aqd-format-check-');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('export.json', (string) json_encode($data, JSON_THROW_ON_ERROR));
        $zip->close();

        try {
            app(ImportProfileExport::class)->handle($user, ImportProfileExportData::fromInput([
                'file' => new UploadedFile($zipPath, 'check.zip', 'application/zip', UPLOAD_ERR_OK, true),
            ]));
        } finally {
            @unlink($zipPath);
        }
    };

    $unmarked = $payload;
    unset($unmarked['format']);
    expect(fn () => $restore($unmarked))->toThrow(ValidationException::class);

    $wrong = $payload;
    $wrong['format'] = 'ipromise-profile-export';
    expect(fn () => $restore($wrong))->toThrow(ValidationException::class);

    expect(fn () => $restore($payload))->not->toThrow(ValidationException::class);
});
