<?php

use App\Features\PromiseTracker\Actions\Data\AssignImportRowData;
use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Actions\Evidence\ReleaseEvidenceFromQuarantine;
use App\Features\PromiseTracker\Actions\Imports\AssignImportRow;
use App\Features\PromiseTracker\Actions\Imports\ConfirmImportRow;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureFromExtraction;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureItem;
use App\Features\PromiseTracker\Actions\Imports\DismissImportRow;
use App\Features\PromiseTracker\Actions\Money\VoidMovement;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Attachments\EvidenceScanner;
use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Enums\CaptureSource;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

function securePromise(User $owner, string $currency = 'MYR', string $amount = '100.00'): Record
{
    $profile = $owner->financialProfiles()->firstOrFail();

    return app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Secure Counterparty',
        'direction' => Direction::Payable->value,
        'amount' => $amount,
    ], $currency));
}

test('assignment rejects currency mismatches and precision-corrupting currency-only edits', function () {
    $owner = User::factory()->create();
    $record = securePromise($owner);
    $obligation = $record->obligations()->sole();
    $profile = $record->profile;

    $row = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput([
        'partyName' => 'Secure Counterparty',
        'amount' => '10.00',
        'currency' => 'USD',
        'occurredOn' => today()->toDateString(),
        'description' => 'Wrong currency capture',
    ]));

    expect(fn () => app(AssignImportRow::class)->handle($owner, $row, AssignImportRowData::fromInput([
        'obligationId' => $obligation->getKey(),
    ])))->toThrow(ValidationException::class);

    $row->forceFill(['currency' => 'MYR'])->save();
    expect(fn () => app(AssignImportRow::class)->handle($owner, $row, AssignImportRowData::fromInput([
        'currency' => 'USD',
    ])))->toThrow(ValidationException::class);

    $assigned = app(AssignImportRow::class)->handle($owner, $row, AssignImportRowData::fromInput([
        'obligationId' => $obligation->getKey(),
        'currency' => 'MYR',
        'amount' => '10.00',
    ]));
    expect($assigned->currency)->toBe('MYR')
        ->and($assigned->amount_minor)->toBe(1000);
});

test('confirmation enforces subject currency and only blocks genuinely required unknowns', function () {
    $owner = User::factory()->create();
    $record = securePromise($owner);
    $obligation = $record->obligations()->sole();
    $profile = $record->profile;

    $row = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput([
        'amount' => '25.00',
        'currency' => 'MYR',
        'occurredOn' => today()->toDateString(),
        'description' => 'No party or direction recorded',
    ]));
    expect($row->unknown_fields)->toContain('party', 'direction');

    $assigned = app(AssignImportRow::class)->handle($owner, $row, AssignImportRowData::fromInput([
        'obligationId' => $obligation->getKey(),
    ]));
    $movement = app(ConfirmImportRow::class)->handle($owner, $assigned);
    expect($movement->status)->toBe(MovementStatus::Confirmed);

    $mismatch = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput([
        'amount' => '5.00',
        'currency' => 'USD',
        'occurredOn' => today()->toDateString(),
        'description' => 'Mismatched',
    ]));
    $mismatch->forceFill(['suggested_obligation_id' => $obligation->getKey(), 'suggested_entry' => 'payment', 'unknown_fields' => []])->save();
    expect(fn () => app(ConfirmImportRow::class)->handle($owner, $mismatch))->toThrow(ValidationException::class);
});

test('identical distinct captures are preserved and dismissed rows are never resurrected', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $payload = [
        'partyName' => 'Repeat Counterparty',
        'amount' => '9.99',
        'currency' => 'MYR',
        'occurredOn' => today()->toDateString(),
        'direction' => 'payable',
        'description' => 'Identical intentional capture',
    ];

    $first = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput($payload));
    $second = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput($payload));
    expect($second->getKey())->not->toBe($first->getKey());

    app(DismissImportRow::class)->handle($owner, $first);
    expect($first->fresh()->status)->toBe(ImportRowStatus::Dismissed);

    $third = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput($payload));
    expect($third->getKey())->not->toBe($first->getKey())
        ->and($third->status)->toBe(ImportRowStatus::Pending)
        ->and($first->fresh()->status)->toBe(ImportRowStatus::Dismissed);
});

test('offline endpoint replays one stable intent key and conflicts on a changed payload', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $payload = [
        'source' => 'manual',
        'partyName' => 'Offline Intent',
        'amount' => '12.50',
        'currency' => 'MYR',
        'occurredOn' => today()->toDateString(),
        'direction' => 'payable',
        'description' => 'Stable intent',
    ];
    $headers = ['X-Submission-Key' => '11111111-1111-4111-8111-111111111111'];

    $first = $this->actingAs($owner)->postJson(route('imports.capture.offline.store', $profile), $payload, $headers);
    $first->assertCreated();
    $second = $this->actingAs($owner)->postJson(route('imports.capture.offline.store', $profile), $payload, $headers);
    $second->assertCreated()->assertJson(['id' => $first->json('id')]);
    expect(ImportRow::query()->whereHas('batch', fn ($query): mixed => $query->where('profile_id', $profile->getKey()))->count())->toBe(1);

    $changed = $payload;
    $changed['amount'] = '99.99';
    $this->actingAs($owner)->postJson(route('imports.capture.offline.store', $profile), $changed, $headers)->assertUnprocessable();

    $distinct = $this->actingAs($owner)->postJson(route('imports.capture.offline.store', $profile), $payload);
    $distinct->assertCreated()->assertJsonMissing(['id' => $first->json('id')]);
});

test('text extraction preserves currency unknowns and per-field provenance', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    $rows = app(CreateCaptureFromExtraction::class)->handle(
        $owner,
        $profile,
        CaptureSource::Statement,
        "2026-03-01 42.50 Mystery charge\n2026-03-02 MYR 10.00 Known charge",
        'Secure Counterparty',
    );

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->currency)->toBeNull()
        ->and($rows[0]->unknown_fields)->toContain('currency')
        ->and($rows[0]->field_provenance['amount'] ?? null)->toBe('extracted_text')
        ->and($rows[0]->field_provenance)->not->toHaveKey('currency')
        ->and($rows[1]->field_provenance['currency'] ?? null)->toBe('extracted_text');
});

test('image extraction retains the original for owner-only manual review', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $png = "\x89PNG\r\n\x1a\n".str_repeat("\x00", 32);

    $rows = app(CreateCaptureFromExtraction::class)->handle($owner, $profile, CaptureSource::Image, $png, 'Secure Counterparty', 'receipt.png');
    expect($rows[0]->original_path)->not->toBeNull();
    Storage::disk('private')->assertExists($rows[0]->original_path);

    config(['ipromise.av.enabled' => true]);
    app()->instance(EvidenceScanner::class, new class implements EvidenceScanner
    {
        public function scan(string $path, ?string $mime): QuarantineStatus
        {
            return QuarantineStatus::ScanClean;
        }
    });
    $rows = app(CreateCaptureFromExtraction::class)->handle($owner, $profile, CaptureSource::Image, $png, 'Secure Counterparty', 'receipt2.png');
    $this->actingAs($owner)->get(route('imports.capture.original', ['profile' => $profile, 'row' => $rows[0]->getKey()]))->assertOk();
    $this->actingAs($other)->get(route('imports.capture.original', ['profile' => $profile, 'row' => $rows[0]->getKey()]))->assertNotFound();
});

test('confirmed captures undo through void correction, never deletion', function () {
    $owner = User::factory()->create();
    $record = securePromise($owner);
    $obligation = $record->obligations()->sole();
    $profile = $record->profile;

    $row = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput([
        'amount' => '15.00',
        'currency' => 'MYR',
        'occurredOn' => today()->toDateString(),
        'description' => 'To be voided',
    ]));
    $assigned = app(AssignImportRow::class)->handle($owner, $row, AssignImportRowData::fromInput([
        'obligationId' => $obligation->getKey(),
    ]));
    $movement = app(ConfirmImportRow::class)->handle($owner, $assigned);
    app(VoidMovement::class)->handle($owner, $movement, VoidMovementData::fromInput([
        'reason' => 'Recorded from the wrong statement',
    ]));

    expect($movement->fresh()->status)->toBe(MovementStatus::Voided)
        ->and($assigned->fresh()->status)->toBe(ImportRowStatus::Matched)
        ->and(ImportRow::query()->whereKey($assigned->getKey())->exists())->toBeTrue();
});

test('pending evidence release rescans and fails closed for unknown signatures', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $record = securePromise($owner);
    $profile = $record->profile;
    Storage::disk('private')->put('attachments/unknown.bin', "\x00\x01\x02\x03\xff\xfe binary");
    Storage::disk('private')->put('attachments/known.pdf', "%PDF-1.4\nbytes");

    $make = (fn (string $path): Attachment => Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $record->getMorphClass(),
        'attachable_id' => $record->getKey(),
        'recorded_by' => $owner->getKey(),
        'original_name' => basename($path),
        'category' => AttachmentCategory::Other,
        'disk_path' => $path,
        'link_url' => null,
        'quarantine_status' => QuarantineStatus::Pending,
    ]));

    $unknown = $make('attachments/unknown.bin');
    expect(fn () => app(ReleaseEvidenceFromQuarantine::class)->handle($owner, $unknown))
        ->toThrow(ValidationException::class);
    expect($unknown->fresh()->quarantine_status)->toBe(QuarantineStatus::Pending);

    config(['ipromise.av.enabled' => true]);
    app()->instance(EvidenceScanner::class, new class implements EvidenceScanner
    {
        public function scan(string $path, ?string $mime): QuarantineStatus
        {
            return QuarantineStatus::ScanClean;
        }
    });
    $known = $make('attachments/known.pdf');
    $known->forceFill(['mime' => 'application/pdf'])->save();
    app(ReleaseEvidenceFromQuarantine::class)->handle($owner, $known);
    expect($known->fresh()->quarantine_status)->toBe(QuarantineStatus::ScanClean);

    $url = URL::temporarySignedRoute('attachments.download', now()->addMinutes(5), ['profile' => $profile, 'attachment' => $known]);
    $this->actingAs($owner)->get($url)->assertOk();
});
