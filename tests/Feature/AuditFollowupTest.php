<?php

use App\Features\PromiseTracker\Actions\Continuity\NominateTrustedContact;
use App\Features\PromiseTracker\Actions\Continuity\ResendTrustedContactVerification;
use App\Features\PromiseTracker\Actions\Continuity\VerifyTrustedContact;
use App\Features\PromiseTracker\Actions\Data\AssignImportRowData;
use App\Features\PromiseTracker\Actions\Data\AttachEvidenceData;
use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\ImportCsvData;
use App\Features\PromiseTracker\Actions\Data\NominateTrustedContactData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Actions\Evidence\AttachEvidence;
use App\Features\PromiseTracker\Actions\Imports\AssignImportRow;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureItem;
use App\Features\PromiseTracker\Actions\Imports\ImportCsv;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ContinuityVerificationCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

function auditOtpCode(): string
{
    $found = null;
    $walk = static function (mixed $value) use (&$walk, &$found): void {
        if ($value instanceof ContinuityVerificationCode) {
            $found = $value->code;

            return;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $walk($item);
            }
        }
    };
    $walk(Notification::sentNotifications());
    if (! is_string($found)) {
        throw new RuntimeException('No continuity code was sent.');
    }

    return $found;
}

test('trusted contact verification can be resent after nomination and old codes stop working', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    $contact = app(NominateTrustedContact::class)->handle($owner, $profile, NominateTrustedContactData::fromInput([
        'name' => 'Resend Recipient',
        'email' => 'resend@example.test',
    ]));
    $firstCode = auditOtpCode();
    $contact->forceFill(['verification_attempts' => 4, 'verification_expires_at' => now()->addMinutes(10)])->save();

    $resent = app(ResendTrustedContactVerification::class)->handle($owner, $contact);
    expect($resent->status)->toBe(TrustedContactStatus::Nominated)
        ->and($resent->verification_attempts)->toBe(4)
        ->and($resent->verification_resends)->toBe(1);

    $secondCode = auditOtpCode();
    if ($secondCode !== $firstCode) {
        expect(fn () => app(VerifyTrustedContact::class)->handle($contact, ShareVerificationData::fromInput(['code' => $firstCode])))
            ->toThrow(ValidationException::class);
        expect($contact->fresh()->verification_attempts)->toBe(5);
    }

    expect(fn () => app(VerifyTrustedContact::class)->handle($contact, ShareVerificationData::fromInput(['code' => $secondCode])))
        ->toThrow(ValidationException::class);

    expect(fn () => app(ResendTrustedContactVerification::class)->handle($owner, $contact))
        ->toThrow(ValidationException::class);

    $other = User::factory()->create();
    $second = app(NominateTrustedContact::class)->handle($owner, $profile, NominateTrustedContactData::fromInput([
        'name' => 'Guarded Resend',
        'email' => 'guarded@example.test',
    ]));
    expect(fn () => app(ResendTrustedContactVerification::class)->handle($other, $second))
        ->toThrow(AuthorizationException::class);

    app(VerifyTrustedContact::class)->handle($second, ShareVerificationData::fromInput(['code' => auditOtpCode()]));
    expect(fn () => app(ResendTrustedContactVerification::class)->handle($owner, $second))
        ->toThrow(ValidationException::class);
});

test('csv duplicate rows are scoped to the uploading user, not the whole profile', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $profile = $first->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $second->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);

    $csv = "occurred_on,currency,amount,description\n2026-01-05,MYR,10.00,Shared row\n";
    $csvReordered = "description,occurred_on,currency,amount\nShared row,2026-01-05,MYR,10.00\n";

    $firstBatch = app(ImportCsv::class)->handle($first, $profile, ImportCsvData::fromInput(['file' => UploadedFile::fake()->createWithContent('rows.csv', $csv)]));
    $secondBatch = app(ImportCsv::class)->handle($second, $profile, ImportCsvData::fromInput(['file' => UploadedFile::fake()->createWithContent('rows-reordered.csv', $csvReordered)]));

    expect($firstBatch->rows()->count())->toBe(1)
        ->and($secondBatch->rows()->count())->toBe(1)
        ->and($secondBatch->getKey())->not->toBe($firstBatch->getKey());
});

test('amount without currency is preserved and becomes minor units only when currency arrives', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Amount Preservation',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));

    $row = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput([
        'partyName' => 'Amount Preservation',
        'amount' => '42.50',
        'occurredOn' => today()->toDateString(),
        'description' => 'No currency yet',
    ]));
    expect($row->amount_minor)->toBeNull()
        ->and($row->amount_major)->toBe('42.50')
        ->and($row->unknown_fields)->toContain('currency', 'amount');

    $assigned = app(AssignImportRow::class)->handle($owner, $row, AssignImportRowData::fromInput([
        'currency' => 'MYR',
        'obligationId' => $record->obligations()->sole()->getKey(),
    ]));
    expect($assigned->amount_minor)->toBe(4250)
        ->and($assigned->unknown_fields)->not->toContain('amount', 'currency');
});

test('attaching identical evidence bytes reuses content instead of dead-ending', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Duplicate Evidence',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $bytes = "%PDF-1.4\nidentical receipt bytes\n%%EOF";

    $first = app(AttachEvidence::class)->handle($owner, $record, AttachEvidenceData::fromInput(
        ['category' => AttachmentCategory::Receipt->value],
        UploadedFile::fake()->createWithContent('receipt.pdf', $bytes),
    ));
    $again = app(AttachEvidence::class)->handle($owner, $record, AttachEvidenceData::fromInput(
        ['category' => AttachmentCategory::Receipt->value],
        UploadedFile::fake()->createWithContent('receipt-copy.pdf', $bytes),
    ));
    expect($again->getKey())->toBe($first->getKey());

    $secondRecord = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Other Record',
        'direction' => Direction::Payable->value,
        'amount' => '5.00',
    ], 'MYR'));
    $copied = app(AttachEvidence::class)->handle($owner, $secondRecord, AttachEvidenceData::fromInput(
        ['category' => AttachmentCategory::Receipt->value],
        UploadedFile::fake()->createWithContent('receipt-again.pdf', $bytes),
    ));
    expect($copied->getKey())->not->toBe($first->getKey())
        ->and($copied->disk_path)->not->toBe($first->disk_path)
        ->and($copied->content_hash)->toBe($first->content_hash);
    Storage::disk('private')->assertExists($copied->disk_path);
});
