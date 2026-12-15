<?php

use App\Features\PromiseTracker\Actions\Continuity\DecryptHandoverPackage;
use App\Features\PromiseTracker\Actions\Continuity\ExportEncryptedHandover;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Records\SetRecordHandoverDisclosure;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\HandoverPackageController;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\HandoverPackageCrypto;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

pest()->use(RefreshDatabase::class);

function handoverMarkedRecord(User $owner, string $partyName): Record
{
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => $partyName,
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    app(SetRecordHandoverDisclosure::class)->handle($owner, $record, true);

    return $record;
}

/** @return array<string, mixed> */
function handoverEnvelope(array $overrides = []): array
{
    $envelope = json_decode(app(HandoverPackageCrypto::class)->encrypt(
        (string) json_encode(['format' => 'ipromise-handover-payload', 'version' => 1], JSON_THROW_ON_ERROR),
        'correct horse battery staple',
    ), true, flags: JSON_THROW_ON_ERROR);

    return array_merge($envelope, $overrides);
}

test('truncated and malformed handover envelopes are rejected before decryption', function () {
    $crypto = app(HandoverPackageCrypto::class);
    $passphrase = 'correct horse battery staple';

    $cases = [
        'truncated tag' => ['tag' => base64_encode(str_repeat("\0", 8))],
        'short salt' => ['salt' => base64_encode(str_repeat("\0", 15))],
        'short nonce' => ['nonce' => base64_encode(str_repeat("\0", 11))],
        'weak iterations' => ['iterations' => 1000],
        'excessive iterations' => ['iterations' => 2_000_001],
        'string iterations' => ['iterations' => '600000'],
        'wrong kdf' => ['kdf' => 'argon2id'],
        'wrong version' => ['version' => 2],
        'non-canonical base64' => ['salt' => str_replace('=', '', handoverEnvelope()['salt'])],
    ];

    foreach ($cases as $overrides) {
        $package = (string) json_encode(handoverEnvelope($overrides), JSON_THROW_ON_ERROR);
        expect(fn () => $crypto->decrypt($package, $passphrase))->toThrow(InvalidArgumentException::class);
    }

    $extraKey = handoverEnvelope(['debug' => 'x']);
    expect(fn () => $crypto->decrypt((string) json_encode($extraKey, JSON_THROW_ON_ERROR), $passphrase))
        ->toThrow(InvalidArgumentException::class);

    $missingKey = handoverEnvelope();
    unset($missingKey['tag']);
    expect(fn () => $crypto->decrypt((string) json_encode($missingKey, JSON_THROW_ON_ERROR), $passphrase))
        ->toThrow(InvalidArgumentException::class);
});

test('handover passphrase and package bounds are enforced in both directions', function () {
    $crypto = app(HandoverPackageCrypto::class);

    expect(fn () => $crypto->encrypt('{}', 'short'))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $crypto->encrypt('{}', str_repeat('a', 1025)))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $crypto->decrypt(str_repeat('a', 25_000_001), 'correct horse battery staple'))
        ->toThrow(InvalidArgumentException::class);

    $package = $crypto->encrypt((string) json_encode(['format' => 'ipromise-handover-payload', 'version' => 1, 'records' => [], 'profile' => ['name' => 'P', 'base_currency' => 'MYR', 'timezone' => 'Asia/Kuala_Lumpur']], JSON_THROW_ON_ERROR), 'correct horse battery staple');
    $payload = app(DecryptHandoverPackage::class)->handle($package, 'correct horse battery staple');
    expect($payload['records'])->toBe([]);
});

test('only the current profile owner can export an encrypted handover package', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $stranger = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    handoverMarkedRecord($owner, 'Owner Only Handover');
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
    ]);

    $export = app(ExportEncryptedHandover::class);
    expect(fn () => $export->handle($editor, $profile, 'correct horse battery staple'))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $export->handle($stranger, $profile, 'correct horse battery staple'))
        ->toThrow(AuthorizationException::class);

    $result = $export->handle($owner, $profile, 'correct horse battery staple');
    expect($result['contents'])->toContain('ipromise-handover');
});

test('handover export follows the current marked set and excludes unmarked records', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $marked = handoverMarkedRecord($owner, 'Still Marked Handover');
    $revoked = handoverMarkedRecord($owner, 'Revoked Before Export Handover');
    app(SetRecordHandoverDisclosure::class)->handle($owner, $revoked, false);
    $revoked->forceFill(['note' => 'REVOKED-RECORD-SECRET'])->save();
    $marked->forceFill(['note' => 'MARKED-RECORD-SECRET'])->save();

    $result = app(ExportEncryptedHandover::class)->handle($owner, $profile, 'correct horse battery staple');
    $payload = json_encode(app(DecryptHandoverPackage::class)->handle($result['contents'], 'correct horse battery staple'), JSON_THROW_ON_ERROR);

    expect($payload)->toContain('Still Marked Handover')
        ->not->toContain('Revoked Before Export Handover')
        ->not->toContain('REVOKED-RECORD-SECRET')
        ->not->toContain('MARKED-RECORD-SECRET');
});

test('handover preview answers no-store and rejects malformed packages as validation errors', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    handoverMarkedRecord($owner, 'Previewable Handover');
    $this->actingAs($owner);

    $controller = app(HandoverPackageController::class);
    $request = Request::create('/legacy/handover-package/preview', 'POST', [
        'package' => '{"format":"nope"}',
        'passphrase' => 'correct horse battery staple',
    ]);
    $request->setUserResolver(fn (): User => $owner);

    try {
        $controller->preview($request, app(DecryptHandoverPackage::class));
        $this->fail('A malformed package must be rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('package');
    }

    $exported = app(ExportEncryptedHandover::class)->handle($owner, $profile, 'correct horse battery staple');
    $validRequest = Request::create('/legacy/handover-package/preview', 'POST', [
        'package' => $exported['contents'],
        'passphrase' => 'correct horse battery staple',
    ]);
    $validRequest->setUserResolver(fn (): User => $owner);
    $response = $controller->preview($validRequest, app(DecryptHandoverPackage::class));

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getContent())->toContain('Previewable Handover');
});

test('oversized handover payloads fail closed instead of producing an unbounded package', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = handoverMarkedRecord($owner, 'Oversized Handover');
    $obligation = $record->obligations()->sole();

    $rows = [];
    for ($index = 0; $index < 160_000; $index++) {
        $rows[] = [
            'id' => (string) Str::uuid(),
            'obligation_id' => $obligation->getKey(),
            'entry' => 'payment',
            'amount_minor' => 100,
            'currency' => 'MYR',
            'occurred_on' => today()->toDateString(),
            'status' => 'confirmed',
            'verification_level' => 'reported',
            'recorded_by' => $owner->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (count($rows) === 2000) {
            DB::table('money_movements')->insert($rows);
            $rows = [];
        }
    }
    if ($rows !== []) {
        DB::table('money_movements')->insert($rows);
    }

    expect(fn () => app(ExportEncryptedHandover::class)->handle($owner, $profile, 'correct horse battery staple'))
        ->toThrow(ValidationException::class);
});
