<?php

use App\Features\PromiseTracker\Actions\Auth\DeleteUserAccount;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\InviteMemberData;
use App\Features\PromiseTracker\Actions\Data\OffsetObligationsData;
use App\Features\PromiseTracker\Actions\Data\RecordGuarantorData;
use App\Features\PromiseTracker\Actions\Data\RecordQuantityReturnData;
use App\Features\PromiseTracker\Actions\Data\SaveChargeTermsData;
use App\Features\PromiseTracker\Actions\Data\SetRecordVisibilityData;
use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Actions\Money\OffsetObligations;
use App\Features\PromiseTracker\Actions\Money\VoidMovement;
use App\Features\PromiseTracker\Actions\Obligations\SaveChargeTerms;
use App\Features\PromiseTracker\Actions\Profiles\InviteMember;
use App\Features\PromiseTracker\Actions\Quantities\ReturnQuantity;
use App\Features\PromiseTracker\Actions\Records\AddRecordGuarantor;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Records\SetRecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\ProfileExport;
use App\Features\PromiseTracker\Domain\Queries\ProfileExportManifest;
use App\Features\PromiseTracker\Domain\Queries\ProfileTotals;
use App\Features\PromiseTracker\Jobs\GenerateProfileExport;
use App\Features\PromiseTracker\Models\ActivityEntry;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ProfileExportStorage;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use OverflowException;

pest()->use(RefreshDatabase::class);

test('profile exports include promises, confirmed movements, returns, attachments, and on-screen totals', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $moneyRecord = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Export person',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Money->value,
        'amount' => '50.00',
    ], (string) $profile->base_currency));
    $quantityRecord = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Export lender',
        'direction' => Direction::Receivable->value,
        'subjectType' => SubjectType::Quantity->value,
        'quantityName' => 'Books',
        'quantityTotal' => '2',
        'quantityUnit' => 'items',
    ], (string) $profile->base_currency));
    app(ReturnQuantity::class)->handle($user, $quantityRecord->obligations->firstOrFail(), RecordQuantityReturnData::fromInput([
        'quantity' => '1',
        'returnedOn' => today()->toDateString(),
        'note' => 'Returned in the export fixture.',
    ]));
    $attachment = Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_id' => $moneyRecord->getKey(),
        'recorded_by' => $user->getKey(),
        'original_name' => 'receipt.pdf',
        'link_url' => 'https://example.com/receipt.pdf',
    ]);

    $this->actingAs($user);
    $jsonResponse = $this->get(route('profile.exports.json', $profile));
    $jsonResponse->assertOk()->assertHeader('Content-Type', 'application/json; charset=UTF-8')->assertHeader('Content-Disposition', 'attachment; filename="ipromise-profile.json"');
    expect($jsonResponse->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    $payload = $jsonResponse->json();

    expect($payload['profile']['id'])->toBe($profile->getKey())
        ->and($payload['records'])->toHaveCount(2)
        ->and($payload['totals'])->toBe(app(ProfileTotals::class)->forProfile($profile, $user))
        ->and($payload['records'][0]['obligations'][0]['confirmed_movements'])->toHaveCount(1)
        ->and($payload['attachments'][0]['id'])->toBe($attachment->getKey())
        ->and($payload['records'][1]['obligations'][0]['quantity']['returned'])->toBe('1.0000')
        ->and($payload['records'][1]['obligations'][0]['confirmed_returns'])->toHaveCount(1)
        ->and($payload['activity'])->not->toBeEmpty()
        ->and(collect($payload['activity'])->pluck('action')->all())->toContain('promise_created');

    $manifestUrl = $payload['attachments'][0]['url'];
    expect($manifestUrl)->toContain('expires=');
    $this->get($manifestUrl)->assertRedirect($attachment->link_url);

    $csvResponse = $this->get(route('profile.exports.csv', $profile));
    $csvResponse->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'attachment; filename="ipromise-profile.csv"')
        ->assertSee('total')
        ->assertSee('5000')
        ->assertSee('receipt.pdf')
        ->assertSee('promise_created');
    expect($csvResponse->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

test('an empty profile has a clean export', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    $payload = $this->actingAs($user)->get(route('profile.exports.json', $profile))->assertOk()->json();

    expect($payload['records'])->toBe([])
        ->and($payload['attachments'])->toBe([])
        ->and($payload['activity'])->toBe([])
        ->and($payload['totals'])->toBe(['to_pay' => [], 'to_receive' => []]);
});

test('member activity exports exclude private charge terms and guarantor subjects', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Private terms record',
        'visibility' => RecordVisibility::Private->value,
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $terms = app(SaveChargeTerms::class)->handle($owner, $obligation, SaveChargeTermsData::fromInput([
        'currency' => 'MYR',
        'mode' => 'manual',
        'kind' => 'interest',
        'rate' => '0.12345678',
        'basis' => 'flat',
        'period' => 'monthly',
        'graceDays' => 0,
        'cap' => '',
        'totalPayable' => '',
        'penaltyKind' => 'none',
        'penaltyValue' => '',
        'allocationOrder' => 'charges_first',
        'isFormal' => false,
        'fixedTotalAgreedUpfront' => false,
    ]));
    $party = $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => 'Private guarantor name',
        'private_owner_id' => $owner->getKey(),
        'status' => PartyStatus::Active,
    ]);
    app(AddRecordGuarantor::class)->handle(
        $owner,
        $record,
        RecordGuarantorData::fromInput(['partyId' => $party->getKey()]),
    );

    $memberActivity = $this->actingAs($member)->get(route('profile.exports.json', $profile))->assertOk()->json('activity');
    $memberActivityJson = json_encode($memberActivity, JSON_THROW_ON_ERROR);
    $ownerActivity = $this->actingAs($owner)->get(route('profile.exports.json', $profile))->assertOk()->json('activity');
    $ownerActivityJson = json_encode($ownerActivity, JSON_THROW_ON_ERROR);

    expect($memberActivityJson)
        ->not->toContain('0.12345678')
        ->not->toContain((string) $terms->terms_hash)
        ->not->toContain('Private guarantor name')
        ->and($ownerActivityJson)
        ->toContain('0.12345678')
        ->toContain((string) $terms->terms_hash)
        ->toContain('Private guarantor name');
});

test('a profile export cannot cross tenancy', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    $this->actingAs($other)
        ->get(route('profile.exports.json', $profile))
        ->assertNotFound();
});

test('large exports are queued above the synchronous row cap', function () {
    $user = User::factory()->create();
    $member = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    Record::factory()->count(ProfileExport::ROW_CAP + 1)->create(['profile_id' => $profile->getKey()]);
    Record::factory()->create([
        'profile_id' => $profile->getKey(),
        'created_by' => $user->getKey(),
        'visibility' => RecordVisibility::Private,
    ]);
    Queue::fake();
    Storage::fake('private');

    $response = $this->actingAs($user)->get(route('profile.exports.json', $profile));

    $response->assertStatus(202)->assertJsonPath('status', 'queued');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    $downloadUrl = (string) $response->json('download_url');
    $exportId = basename((string) parse_url($downloadUrl, PHP_URL_PATH));
    parse_str((string) parse_url($downloadUrl, PHP_URL_QUERY), $query);
    $expiresAt = (int) $query['expires'];
    Storage::disk('private')->put(ProfileExportStorage::path($profile->getKey(), $exportId, 'json', $expiresAt), new ProfileExportManifest($profile->getKey(), $user->getKey(), [], [], [], [])->toJson()."\nprivate export");
    $download = $this->actingAs($user)->get($downloadUrl)->assertOk()->assertDownload('ipromise-profile.json')->assertStreamedContent('private export');
    expect($download->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    $this->actingAs($user)->get(str_replace('signature=', 'signature=invalid', $downloadUrl))->assertNotFound();
    $this->actingAs($member)->get($downloadUrl)->assertNotFound();
    Queue::assertPushed(GenerateProfileExport::class, fn (GenerateProfileExport $job): bool => $job->profileId === $profile->getKey() && $job->userId === $user->getKey() && $job->format === 'json' && $job->expiresAt === $expiresAt);
});

test('queued export jobs write a downloadable file', function () {
    Storage::fake('private');
    $expiry = now()->addDay();
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $job = new GenerateProfileExport($profile->getKey(), $user->getKey(), 'json', 'export-one', $expiry->timestamp);

    $job->handle(app(ProfileExport::class), app(ProfileAccess::class));

    Storage::disk('private')->assertExists(ProfileExportStorage::path($profile->getKey(), 'export-one', 'json', $expiry->timestamp));
    $bundle = app(ProfileExportStorage::class)->open($profile->getKey(), 'export-one', 'json', $expiry->timestamp);
    expect($bundle)->not->toBeNull();
    fclose($bundle['contents']);
});

test('queued exports are blocked when a shared record becomes private before download', function () {
    Storage::fake('private');
    $expiry = now()->addDay();
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $record = Record::factory()->create(['profile_id' => $profile->getKey(), 'title' => 'Shared at export time']);
    $exportId = 'privacy-recheck';
    $job = new GenerateProfileExport($profile->getKey(), $editor->getKey(), 'json', $exportId, $expiry->timestamp);
    $job->handle(app(ProfileExport::class), app(ProfileAccess::class));
    $record->forceFill(['visibility' => RecordVisibility::Private])->save();
    $downloadUrl = URL::temporarySignedRoute('profile.exports.download', $expiry, [
        'profile' => $profile,
        'format' => 'json',
        'export' => $exportId,
        'user_id' => $editor->getKey(),
    ]);

    $this->actingAs($editor)->get($downloadUrl)->assertNotFound();
});

test('queued CSV and JSON use a manifest from the exact exported records', function () {
    Storage::fake('private');
    $expiry = now()->addDay();
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = Record::factory()->create(['profile_id' => $profile->getKey()]);
    $other = User::factory()->create();
    Record::factory()->create(['profile_id' => $other->financialProfiles()->firstOrFail()->getKey()]);

    foreach (['csv', 'json'] as $format) {
        $job = new GenerateProfileExport($profile->getKey(), $user->getKey(), $format, 'manifest-'.$format, $expiry->timestamp);
        app()->call($job->handle(...));
        $bundle = app(ProfileExportStorage::class)->open($profile->getKey(), 'manifest-'.$format, $format, $expiry->timestamp);
        expect($bundle['manifest']->recordIds)->toBe([$record->getKey()]);
        fclose($bundle['contents']);
    }
});

test('CSV exports distinguish voided returns from confirmed returns', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Quantity export',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Quantity->value,
        'quantityName' => 'Books',
        'quantityTotal' => '3',
        'quantityUnit' => 'items',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $confirmed = $obligation->quantityReturns()->create([
        'quantity' => '1.0000',
        'occurred_on' => today(),
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);
    $voided = $obligation->quantityReturns()->create([
        'quantity' => '1.0000',
        'occurred_on' => today(),
        'status' => MovementStatus::Voided,
        'void_reason' => 'Incorrect return',
        'recorded_by' => $user->getKey(),
    ]);

    $export = app(ProfileExport::class);
    $csv = $export->file($profile, $user, 'csv');
    $rows = collect(explode("\n", trim($csv['contents'])))
        ->map(static fn (string $line): array => str_getcsv($line, escape: ''))
        ->filter(static fn (array $row): bool => ($row[0] ?? '') === 'return')
        ->keyBy(static fn (array $row): string => (string) $row[1]);

    expect($csv['record_ids'])->toBe([$record->getKey()])
        ->and($rows->get($confirmed->getKey())[6])->toBe('confirmed')
        ->and($rows->get($voided->getKey())[6])->toBe('voided')
        ->and($export->payload($profile, $user)['records'][0]['obligations'][0]['quantity']['returned'])->toBe('1.0000');
});

test('streamed JSON preserves the full payload and manifest across record batches', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $other = User::factory()->create();
    Record::factory()->create(['profile_id' => $other->financialProfiles()->firstOrFail()->getKey()]);
    Record::factory()->count(205)->create(['profile_id' => $profile->getKey()]);
    $export = app(ProfileExport::class);
    $file = $export->file($profile, $user, 'json');
    $payload = json_decode($file['contents'], true, flags: JSON_THROW_ON_ERROR);

    expect($payload)->toBe($export->payload($profile, $user))
        ->and($payload['records'])->toHaveCount(205)
        ->and($file['record_ids'])->toBe(array_column($payload['records'], 'id'));
});

test('queued export downloads reject malformed and duplicate record manifests', function () {
    Storage::fake('private');
    $expiry = now()->addDay();
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = Record::factory()->create(['profile_id' => $profile->getKey()]);
    $exportId = 'invalid-manifest';
    $path = ProfileExportStorage::path($profile->getKey(), $exportId, 'json', $expiry->timestamp);
    Storage::disk('private')->put($path, '{}');
    $downloadUrl = URL::temporarySignedRoute('profile.exports.download', $expiry, [
        'profile' => $profile,
        'format' => 'json',
        'export' => $exportId,
        'user_id' => $user->getKey(),
    ]);

    foreach ([['invalid-uuid'], [[$record->getKey()]], [$record->getKey(), $record->getKey()]] as $invalid) {
        Storage::disk('private')->put($path, json_encode(['profile_id' => $profile->getKey(), 'user_id' => $user->getKey(), 'record_ids' => $invalid, 'attachment_ids' => [], 'activity_ids' => [], 'party_ids' => []], JSON_THROW_ON_ERROR)."\n{}");
        $this->actingAs($user)->get($downloadUrl)->assertNotFound();
    }

    Storage::disk('private')->put($path, new ProfileExportManifest($profile->getKey(), $user->getKey(), [$record->getKey()], [], [], [])->toJson()."\n{}");
    $this->actingAs($user)->get($downloadUrl)->assertOk();
});

test('export totals and ZIP attachments are constrained to the exported record snapshot', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $first = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Included',
        'direction' => Direction::Payable->value,
        'amount' => '25.00',
    ], 'MYR'));
    $second = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Excluded',
        'direction' => Direction::Payable->value,
        'amount' => '50.00',
    ], 'MYR'));
    $attachment = Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_id' => $first->getKey(),
        'recorded_by' => $user->getKey(),
    ]);
    Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_id' => $second->getKey(),
        'recorded_by' => $user->getKey(),
    ]);

    $ids = [(string) $first->getKey()];
    expect(app(ProfileTotals::class)->forProfile($profile, $user, $ids))->toBe([
        'to_pay' => ['MYR' => 2500],
        'to_receive' => [],
    ]);
    expect(collect(app(ProfileExport::class)->attachmentFiles($profile, $user, $ids))->pluck('id')->all())->toBe([$attachment->getKey()])
        ->and(collect(app(ProfileExport::class)->attachmentFiles($profile, $user, [])))->toBeEmpty();
});

test('exports redact linked movement identities outside the viewer scope without losing visible history', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
    ]);
    $records = [];
    foreach ([Direction::Payable, Direction::Receivable] as $direction) {
        $records[] = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Offset counterparty',
            'purpose' => $direction->value,
            'direction' => $direction->value,
            'amount' => '100.00',
            'visibility' => RecordVisibility::Shared->value,
        ], 'MYR'));
    }
    $pair = app(OffsetObligations::class)->handle($owner, OffsetObligationsData::fromInput([
        'payableObligationId' => $records[0]->obligations()->firstOrFail()->getKey(),
        'receivableObligationId' => $records[1]->obligations()->firstOrFail()->getKey(),
        'amount' => '25.00',
        'currency' => 'MYR',
        'occurredOn' => today($profile->timezone)->toDateString(),
        'agreementAttested' => true,
    ]));
    app(VoidMovement::class)->handle($owner, $pair['payable'], VoidMovementData::fromInput(['reason' => 'Correction']));
    app(SetRecordVisibility::class)->handle($owner, $records[1], SetRecordVisibilityData::fromInput(['visibility' => RecordVisibility::Private->value]));

    $export = app(ProfileExport::class);
    $ownerPayload = $export->payload($profile, $owner);
    $memberPayload = $export->payload($profile, $member);
    $memberJson = $export->toJson($profile, $member);
    $memberCsv = $export->toCsv($profile, $member);

    expect($ownerPayload['restorable'])->toBeTrue()
        ->and($memberPayload['restorable'])->toBeFalse()
        ->and($memberPayload['records'])->toHaveCount(1)
        ->and($memberJson)->toContain($pair['payable']->getKey())
        ->and($memberJson)->not->toContain($pair['receivable']->getKey())
        ->and($memberCsv)->not->toContain($pair['receivable']->getKey())
        ->and(json_decode($memberJson, true, flags: JSON_THROW_ON_ERROR))->toBe($memberPayload);
});

test('CSV export neutralizes spreadsheet formulas without modifying JSON or ledger amounts', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $title = '=HYPERLINK("https://example.test","Open")';
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Formula test',
        'purpose' => $title,
        'direction' => Direction::Payable->value,
        'amount' => '50.00',
    ], (string) $profile->base_currency));
    $filename = '@SUM(1,2).pdf';
    Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_id' => $record->getKey(),
        'recorded_by' => $user->getKey(),
        'original_name' => $filename,
        'link_url' => 'https://example.test/receipt.pdf',
    ]);

    $export = app(ProfileExport::class);
    $csv = $export->toCsv($profile, $user);
    $stream = fopen('php://temp', 'w+');
    expect($stream)->not->toBeFalse();
    fwrite($stream, $csv);
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, escape: '')) !== false) {
        $rows[] = $row;
    }
    fclose($stream);

    expect(collect($rows)->firstWhere(0, 'record')[4])->toBe("'".$title)
        ->and(collect($rows)->firstWhere(0, 'attachment')[4])->toBe("'".$filename)
        ->and(collect($rows)->firstWhere(0, 'movement')[8])->toBe('5000')
        ->and($export->payload($profile, $user)['records'][0]['title'])->toBe($title)
        ->and($export->payload($profile, $user)['attachments'][0]['original_name'])->toBe($filename);
});

test('export activity denies unknown subject types instead of treating them as workspace wide', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    ActivityEntry::query()->create([
        'profile_id' => $profile->getKey(),
        'actor_user_id' => $user->getKey(),
        'subject_type' => 'unclassified-private-subject',
        'subject_id' => $profile->getKey(),
        'action' => 'unknown_private_activity',
        'after' => ['note' => 'Confidential unclassified activity'],
        'occurred_at' => now(),
    ]);

    $export = app(ProfileExport::class);
    expect($export->payload($profile, $user)['activity'])->toBe([])
        ->and($export->toJson($profile, $user))->not->toContain('Confidential unclassified activity')
        ->and($export->toCsv($profile, $user))->not->toContain('Confidential unclassified activity');
});

test('queued exports recheck exported independent directory activity', function () {
    Storage::fake('private');
    $expiry = now()->addDay();
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate(['profile_id' => $profile->getKey(), 'user_id' => $viewer->getKey(), 'role' => MemberRole::Viewer, 'accepted_at' => now()]);
    $party = $profile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'Directory only subject', 'status' => PartyStatus::Active]);
    $activity = ActivityEntry::query()->create([
        'profile_id' => $profile->getKey(), 'actor_user_id' => $owner->getKey(), 'subject_type' => $party->getMorphClass(), 'subject_id' => $party->getKey(),
        'action' => 'party_created', 'after' => ['name' => 'Directory only subject'], 'occurred_at' => now(),
    ]);
    $exportId = 'directory-activity';
    $job = new GenerateProfileExport($profile->getKey(), $viewer->getKey(), 'json', $exportId, $expiry->timestamp);
    app()->call($job->handle(...));
    $url = URL::temporarySignedRoute('profile.exports.download', $expiry, ['profile' => $profile, 'format' => 'json', 'export' => $exportId, 'user_id' => $viewer->getKey()]);
    $bundle = app(ProfileExportStorage::class)->open($profile->getKey(), $exportId, 'json', $expiry->timestamp);
    $manifest = $bundle['manifest'];
    fclose($bundle['contents']);
    expect($manifest->recordIds)->toBe([])->and($manifest->activityIds)->toContain($activity->getKey());
    $this->actingAs($viewer)->get($url)->assertOk();
    $party->forceFill(['private_owner_id' => $owner->getKey()])->save();
    $this->get($url)->assertNotFound();
});

test('queued exports deny a removed attachment even when its record remains visible', function () {
    Storage::fake('private');
    $expiry = now()->addDay();
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Attachment scope', 'direction' => Direction::Payable->value, 'amount' => '10.00',
    ], 'MYR'));
    $attachment = Attachment::factory()->create([
        'profile_id' => $profile->getKey(), 'attachable_id' => $record->getKey(), 'recorded_by' => $user->getKey(),
        'original_name' => 'Sensitive evidence.pdf', 'link_url' => 'https://example.test/evidence',
    ]);
    $exportId = 'attachment-scope';
    $job = new GenerateProfileExport($profile->getKey(), $user->getKey(), 'csv', $exportId, $expiry->timestamp);
    app()->call($job->handle(...));
    $url = URL::temporarySignedRoute('profile.exports.download', $expiry, ['profile' => $profile, 'format' => 'csv', 'export' => $exportId, 'user_id' => $user->getKey()]);
    $bundle = app(ProfileExportStorage::class)->open($profile->getKey(), $exportId, 'csv', $expiry->timestamp);
    $manifest = $bundle['manifest'];
    fclose($bundle['contents']);
    expect($manifest->attachmentIds)->toBe([$attachment->getKey()]);
    $this->actingAs($user)->get($url)->assertOk();
    $attachment->delete();
    $this->get($url)->assertNotFound();
    expect($record->fresh())->not->toBeNull();
});

test('a retry publishes one coherent export while an open download retains its original bytes and scope', function () {
    Storage::fake('private');
    $expiry = now()->addDay();
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = Record::factory()->create(['profile_id' => $profile->getKey()]);
    $storage = app(ProfileExportStorage::class);
    $first = fopen('php://temp', 'w+');
    fwrite($first, 'original payload');
    rewind($first);
    $storage->put($profile->getKey(), 'retry', 'json', $expiry->timestamp, $first, new ProfileExportManifest($profile->getKey(), $user->getKey(), [$record->getKey()], [], [], []));
    fclose($first);

    $opened = $storage->open($profile->getKey(), 'retry', 'json', $expiry->timestamp);
    $second = fopen('php://temp', 'w+');
    fwrite($second, 'replacement payload');
    rewind($second);
    $storage->put($profile->getKey(), 'retry', 'json', $expiry->timestamp, $second, new ProfileExportManifest($profile->getKey(), $user->getKey(), [], [], [], []));
    fclose($second);

    $latest = $storage->open($profile->getKey(), 'retry', 'json', $expiry->timestamp);
    expect($opened['manifest']->recordIds)->toBe([$record->getKey()])
        ->and(stream_get_contents($opened['contents']))->toBe('original payload')
        ->and($latest['manifest']->recordIds)->toBe([])
        ->and(stream_get_contents($latest['contents']))->toBe('replacement payload')
        ->and(Storage::disk('private')->allFiles())->toBe([ProfileExportStorage::path($profile->getKey(), 'retry', 'json', $expiry->timestamp)]);
    fclose($opened['contents']);
    fclose($latest['contents']);
});

test('expired export artifacts cannot be downloaded or republished by a stale retry', function () {
    Storage::fake('private');
    $this->freezeTime();
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $expiry = now()->addMinute();
    $activeExpiry = now()->addHour();
    $job = new GenerateProfileExport($profile->getKey(), $user->getKey(), 'json', 'expiring', $expiry->timestamp);
    $active = new GenerateProfileExport($profile->getKey(), $user->getKey(), 'json', 'active', $activeExpiry->timestamp);
    $job->handle(app(ProfileExport::class), app(ProfileAccess::class));
    $active->handle(app(ProfileExport::class), app(ProfileAccess::class));
    $expiredPath = ProfileExportStorage::path($profile->getKey(), 'expiring', 'json', $expiry->timestamp);
    $activePath = ProfileExportStorage::path($profile->getKey(), 'active', 'json', $activeExpiry->timestamp);
    Storage::disk('private')->assertExists([$expiredPath, $activePath]);

    $this->travel(2)->minutes();

    expect(app(ProfileExportStorage::class)->open($profile->getKey(), 'expiring', 'json', $expiry->timestamp))->toBeNull();
    $this->artisan('exports:expire')->assertSuccessful();
    Storage::disk('private')->assertMissing($expiredPath);
    Storage::disk('private')->assertExists($activePath);

    $job->handle(app(ProfileExport::class), app(ProfileAccess::class));
    Storage::disk('private')->assertMissing($expiredPath);
    Storage::disk('private')->assertExists($activePath);
});

test('queued export jobs finish without publishing for deleted or no longer authorized accounts', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $membership = ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $expiry = now()->addDay()->timestamp;
    $job = new GenerateProfileExport($profile->getKey(), $member->getKey(), 'json', 'revoked', $expiry);
    $membership->forceFill(['revoked_at' => now()])->save();
    app()->call($job->handle(...));

    $membership->forceFill(['revoked_at' => null])->save();
    $profile->forceFill(['is_archived' => true])->save();
    app()->call($job->handle(...));

    $profile->forceFill(['is_archived' => false])->save();
    app(DeleteUserAccount::class)->handle($member);
    app()->call($job->handle(...));

    $ownerJob = new GenerateProfileExport($profile->getKey(), $owner->getKey(), 'csv', 'removed-profile', $expiry);
    $profile->delete();
    app()->call($ownerJob->handle(...));

    expect(Storage::disk('private')->allFiles())->toBe([]);
});

test('workspace member exports omit owner-only invitation and credential history', function (MemberRole $role) {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::factory()->create(['profile_id' => $profile->getKey(), 'user_id' => $member->getKey(), 'role' => $role, 'accepted_at' => now()]);
    app(InviteMember::class)->handle($owner, $profile, InviteMemberData::fromInput([
        'email' => 'private-invite@example.test',
        'role' => MemberRole::Editor->value,
    ]));
    $export = app(ProfileExport::class);
    expect(collect($export->payload($profile, $owner)['activity'])->pluck('action')->all())->toContain('member_invited')
        ->and(collect($export->payload($profile, $member)['activity'])->pluck('action')->all())->not->toContain('member_invited')
        ->and($export->toCsv($profile, $member))->not->toContain('private-invite@example.test')
        ->and($export->toJson($profile, $member))->not->toContain('private-invite@example.test');
})->with([MemberRole::Viewer, MemberRole::Editor]);

test('non-zip export writes fail closed when actual bytes exceed the byte limit', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    Record::factory()->create(['profile_id' => $profile->getKey(), 'title' => 'Bounded export record']);

    foreach (['csv', 'json'] as $format) {
        $handle = fopen('php://temp', 'w+');
        expect(fn () => app(ProfileExport::class)->write($profile, $user, $format, $handle, false, 128))
            ->toThrow(OverflowException::class);
        fclose($handle);
    }
});

test('synchronous csv exports fall back to the queue when actual bytes exceed the sync limit', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = Record::factory()->create(['profile_id' => $profile->getKey(), 'title' => 'Heavy activity export']);
    ActivityEntry::factory()->count(90)->create([
        'profile_id' => $profile->getKey(),
        'actor_user_id' => $user->getKey(),
        'subject_type' => $record->getMorphClass(),
        'subject_id' => $record->getKey(),
        'after' => ['blob' => str_repeat('x', 200000)],
    ]);
    Queue::fake();

    $this->actingAs($user)->get(route('profile.exports.csv', $profile))
        ->assertStatus(202)
        ->assertJsonPath('status', 'queued');

    Queue::assertPushed(GenerateProfileExport::class, fn (GenerateProfileExport $job): bool => $job->format === 'csv' && $job->profileId === $profile->getKey());
});

test('oversized queued exports answer downloads with a localized failure', function () {
    Storage::fake('private');
    $expiry = now()->addDay();
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    app(ProfileExportStorage::class)->fail($profile->getKey(), 'too-large', 'csv', $expiry->timestamp);
    $downloadUrl = URL::temporarySignedRoute('profile.exports.download', $expiry, [
        'profile' => $profile,
        'format' => 'csv',
        'export' => 'too-large',
        'user_id' => $user->getKey(),
    ]);

    $this->actingAs($user)->get($downloadUrl)
        ->assertStatus(422)
        ->assertSee(__('promises.export_too_large'), false);
    Storage::disk('private')->assertMissing(ProfileExportStorage::path($profile->getKey(), 'too-large', 'csv', $expiry->timestamp));
});
