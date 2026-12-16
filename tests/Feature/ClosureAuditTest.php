<?php

use App\Features\PromiseTracker\Actions\Continuity\NominateTrustedContact;
use App\Features\PromiseTracker\Actions\Continuity\ResendTrustedContactVerification;
use App\Features\PromiseTracker\Actions\Continuity\VerifyTrustedContact;
use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\AllocateCaptureRowData;
use App\Features\PromiseTracker\Actions\Data\AssignImportRowData;
use App\Features\PromiseTracker\Actions\Data\AttachEvidenceData;
use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\ImportCsvData;
use App\Features\PromiseTracker\Actions\Data\NominateTrustedContactData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Actions\Evidence\AttachEvidence;
use App\Features\PromiseTracker\Actions\Imports\AllocateCaptureRow;
use App\Features\PromiseTracker\Actions\Imports\AssignImportRow;
use App\Features\PromiseTracker\Actions\Imports\ConfirmImportRow;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureFromExtraction;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureItem;
use App\Features\PromiseTracker\Actions\Imports\ImportCsv;
use App\Features\PromiseTracker\Actions\Obligations\AddObligation;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\RequestShareVerification;
use App\Features\PromiseTracker\Actions\Shares\VerifyShareVerification;
use App\Features\PromiseTracker\Domain\Attachments\EvidenceScanner;
use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Enums\CaptureSource;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\EvidenceProvenance;
use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\BillingWebhookController;
use App\Features\PromiseTracker\Models\ActivityEntry;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ShareVerificationCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

function closurePromise(User $owner, string $partyName = 'Closure Counterparty', string $amount = '100.00'): Record
{
    $profile = $owner->financialProfiles()->firstOrFail();

    return app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => $partyName,
        'direction' => Direction::Payable->value,
        'amount' => $amount,
    ], 'MYR'));
}

function closureFakeAvClean(): void
{
    config(['ipromise.av.enabled' => true]);
    app()->instance(EvidenceScanner::class, new class implements EvidenceScanner
    {
        public function scan(string $path, ?string $mime): QuarantineStatus
        {
            return QuarantineStatus::ScanClean;
        }
    });
}

test('subject currency inference parses retained amount_major so confirmation is unblocked', function () {
    $owner = User::factory()->create();
    $record = closurePromise($owner);
    $obligation = $record->obligations()->sole();
    $profile = $record->profile;

    $row = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput([
        'partyName' => 'Closure Counterparty',
        'amount' => '42.50',
        'occurredOn' => today()->toDateString(),
        'description' => 'Subject inferred currency',
    ]));
    expect($row->currency)->toBeNull()
        ->and($row->amount_major)->toBe('42.50')
        ->and($row->unknown_fields)->toContain('currency', 'amount');

    $assigned = app(AssignImportRow::class)->handle($owner, $row, AssignImportRowData::fromInput([
        'obligationId' => $obligation->getKey(),
    ]));
    expect($assigned->currency)->toBe('MYR')
        ->and($assigned->amount_minor)->toBe(4250)
        ->and($assigned->unknown_fields)->not->toContain('currency', 'amount');

    $movement = app(ConfirmImportRow::class)->handle($owner, $assigned);
    expect($movement->amount_minor)->toBe(4250);
});

test('possible duplicate flag is re-evaluated against the assigned obligation', function () {
    $owner = User::factory()->create();
    $record = closurePromise($owner);
    $first = $record->obligations()->sole();
    $second = app(AddObligation::class)->handle($owner, $record, AddObligationData::fromInput([
        'direction' => Direction::Payable->value,
        'amount' => '50.00',
    ], 'MYR'));
    $profile = $record->profile;

    $row = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput([
        'partyName' => 'Closure Counterparty',
        'amount' => '100.00',
        'currency' => 'MYR',
        'occurredOn' => $first->moneyMovements()->where('entry', 'opening_balance')->firstOrFail()->occurred_on->toDateString(),
        'direction' => 'payable',
        'description' => $first->title,
    ]));
    expect($row->suggested_obligation_id)->toBe($first->getKey())
        ->and($row->unknown_fields)->toContain('possible_duplicate');

    $assigned = app(AssignImportRow::class)->handle($owner, $row, AssignImportRowData::fromInput([
        'obligationId' => $second->getKey(),
        'amount' => '40.00',
    ]));
    expect($assigned->unknown_fields)->not->toContain('possible_duplicate');
});

test('zero-item extraction still creates a manual-review row linked to the retained original', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Length 4 >>\nstream\njunk\nendstream\n%%EOF";

    $rows = app(CreateCaptureFromExtraction::class)->handle($owner, $profile, CaptureSource::Pdf, $pdf, 'Closure Counterparty', 'empty.pdf');
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->status)->toBe(ImportRowStatus::Pending)
        ->and($rows[0]->original_path)->not->toBeNull();
    Storage::disk('private')->assertExists($rows[0]->original_path);
});

test('confirming an extracted capture promotes its original onto the movement', function () {
    Storage::fake('private');
    closureFakeAvClean();
    $owner = User::factory()->create();
    $record = closurePromise($owner);
    $obligation = $record->obligations()->sole();
    $profile = $record->profile;
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Length 60 >>\nstream\nBT (2026-03-01 MYR 30.00 Promoted receipt REF PROMO-1) Tj ET\nendstream\n%%EOF";

    $rows = app(CreateCaptureFromExtraction::class)->handle($owner, $profile, CaptureSource::Pdf, $pdf, 'Closure Counterparty', 'promo.pdf');
    $row = $rows[0];
    expect($row->original_quarantine_status)->toBe(QuarantineStatus::ScanClean);

    $assigned = app(AssignImportRow::class)->handle($owner, $row, AssignImportRowData::fromInput([
        'obligationId' => $obligation->getKey(),
        'direction' => 'payable',
    ]));
    $movement = app(ConfirmImportRow::class)->handle($owner, $assigned);

    $attachment = $movement->attachments()->sole();
    expect($attachment->category)->toBe(AttachmentCategory::Statement)
        ->and($attachment->provenance)->toBe(EvidenceProvenance::SupportingDocument)
        ->and($attachment->is_shared)->toBeFalse()
        ->and($attachment->quarantine_status)->toBe(QuarantineStatus::ScanClean);
    Storage::disk('private')->assertExists($attachment->disk_path);

    $url = URL::temporarySignedRoute('attachments.download', now()->addMinutes(5), ['profile' => $profile, 'attachment' => $attachment]);
    $this->actingAs($owner)->get($url)->assertOk();
});

test('allocating a split capture promotes the original onto the first movement only', function () {
    Storage::fake('private');
    closureFakeAvClean();
    $owner = User::factory()->create();
    $record = closurePromise($owner);
    $first = $record->obligations()->sole();
    $second = app(AddObligation::class)->handle($owner, $record, AddObligationData::fromInput([
        'direction' => Direction::Payable->value,
        'amount' => '50.00',
    ], 'MYR'));
    $profile = $record->profile;
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Length 55 >>\nstream\nBT (2026-03-02 MYR 90.00 Split pdf REF SPLIT-PDF) Tj ET\nendstream\n%%EOF";

    $rows = app(CreateCaptureFromExtraction::class)->handle($owner, $profile, CaptureSource::Pdf, $pdf, 'Closure Counterparty', 'split.pdf');
    $movements = app(AllocateCaptureRow::class)->handle($owner, $rows[0], AllocateCaptureRowData::fromInput([
        'allocations' => [
            ['obligationId' => $first->getKey(), 'amount' => '50.00'],
            ['obligationId' => $second->getKey(), 'amount' => '40.00'],
        ],
    ]));

    expect($movements[0]->attachments()->count())->toBe(1)
        ->and($movements[1]->attachments()->count())->toBe(0);
});

test('identical CSV file from a second uploader creates their own batch and rows', function () {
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
    $csv = "occurred_on,currency,amount,description\n2026-01-05,MYR,10.00,Shared file row\n";

    $firstBatch = app(ImportCsv::class)->handle($first, $profile, ImportCsvData::fromInput(['file' => UploadedFile::fake()->createWithContent('rows.csv', $csv)]));
    $secondBatch = app(ImportCsv::class)->handle($second, $profile, ImportCsvData::fromInput(['file' => UploadedFile::fake()->createWithContent('rows.csv', $csv)]));

    expect($secondBatch->getKey())->not->toBe($firstBatch->getKey())
        ->and($secondBatch->rows()->count())->toBe(1)
        ->and($secondBatch->created_by)->toBe($second->getKey());
});

test('same-parent duplicate attach updates requested category sharing and provenance explicitly', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $record = closurePromise($owner);
    $bytes = "%PDF-1.4\nidentical bytes\n%%EOF";

    $first = app(AttachEvidence::class)->handle($owner, $record, AttachEvidenceData::fromInput([
        'category' => AttachmentCategory::Receipt->value,
        'shared' => false,
        'provenance' => EvidenceProvenance::SupportingDocument->value,
    ], UploadedFile::fake()->createWithContent('receipt.pdf', $bytes)));

    $again = app(AttachEvidence::class)->handle($owner, $record, AttachEvidenceData::fromInput([
        'category' => AttachmentCategory::Agreement->value,
        'shared' => true,
        'provenance' => EvidenceProvenance::Recollection->value,
    ], UploadedFile::fake()->createWithContent('receipt-copy.pdf', $bytes)));

    expect($again->getKey())->toBe($first->getKey())
        ->and($again->fresh()->category)->toBe(AttachmentCategory::Agreement)
        ->and($again->fresh()->is_shared)->toBeTrue()
        ->and($again->fresh()->provenance)->toBe(EvidenceProvenance::Recollection)
        ->and($record->profile->activityEntries()->where('action', 'evidence_attachment_updated')->exists())->toBeTrue();
});

test('trusted contact resend preserves attempts within the window and caps resends', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $contact = app(NominateTrustedContact::class)->handle($owner, $profile, NominateTrustedContactData::fromInput([
        'name' => 'Window Recipient',
        'email' => 'window@example.test',
    ]));
    $contact->forceFill(['verification_attempts' => 4])->save();

    $this->travel(61)->seconds();
    $resent = app(ResendTrustedContactVerification::class)->handle($owner, $contact);
    expect($resent->verification_attempts)->toBe(4)
        ->and($resent->verification_resends)->toBe(2);

    expect(fn () => app(VerifyTrustedContact::class)->handle($contact, ShareVerificationData::fromInput(['code' => '000000'])))
        ->toThrow(ValidationException::class);
    expect($contact->fresh()->verification_attempts)->toBe(5);

    expect(fn () => app(ResendTrustedContactVerification::class)->handle($owner, $contact))
        ->toThrow(ValidationException::class);

    $contact->forceFill(['verification_resends' => 3, 'verification_attempts' => 0])->save();
    expect(fn () => app(ResendTrustedContactVerification::class)->handle($owner, $contact))
        ->toThrow(ValidationException::class);

    $contact->forceFill(['verification_resends' => 3, 'verification_attempts' => 5, 'verification_window_started_at' => now()->subMinutes(61), 'verification_expires_at' => now()->subMinute()])->save();
    $afterWindow = app(ResendTrustedContactVerification::class)->handle($owner, $contact);
    expect($afterWindow->verification_attempts)->toBe(0)
        ->and($afterWindow->verification_resends)->toBe(1);
});

test('share OTP wrong-code exhaustion persists across attempts', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $record = closurePromise($owner);
    $party = $record->counterparties()->firstOrFail();
    PartyContact::query()->create([
        'party_id' => $party->getKey(),
        'label' => 'email',
        'value' => 'closure@example.test',
        'is_primary' => true,
        'created_by' => $owner->getKey(),
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $party->getKey()]))['share'];

    app(RequestShareVerification::class)->handle($share);
    $code = null;
    $walk = static function (mixed $value) use (&$walk, &$code): void {
        if ($value instanceof ShareVerificationCode) {
            $code = $value->code;

            return;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $walk($item);
            }
        }
    };
    $walk(Notification::sentNotifications());
    expect($code)->not->toBeNull();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        try {
            app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => '000000']));
            $this->fail('Wrong code '.$attempt.' was accepted.');
        } catch (ValidationException) {
            expect($share->fresh()->verification_attempts)->toBe($attempt);
        }
    }

    expect(fn () => app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => (string) $code])))
        ->toThrow(ValidationException::class);
});

test('scheduler-generated charges carry no user recorder and a scheduler origin', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false, 'timezone' => 'UTC'])->save();
    $record = closurePromise($owner, 'Scheduler Charges');
    $obligation = $record->obligations()->sole();
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'daily',
        'rate' => '0.01000000',
        'penalty_kind' => 'fixed',
        'penalty_value' => 100,
        'last_charge_on' => today(),
        'next_charge_on' => today()->addDay(),
    ]);
    $obligation->forceFill(['due_on' => today()->subDays(2)])->save();

    $this->artisan('charges:generate-due')->assertExitCode(0);

    $penalty = $obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->firstOrFail();
    expect($penalty->recorded_by)->toBeNull()
        ->and($penalty->calculation['generated_by'])->toBe('scheduler');

    $proposalActivity = ActivityEntry::query()
        ->where('action', 'charge_proposed')
        ->where('subject_id', $penalty->getKey())
        ->firstOrFail();
    expect($proposalActivity->actor_user_id)->toBeNull();
});

test('concurrent billing webhook deliveries apply exactly once', function () {
    expect(function_exists('pcntl_fork'))->toBeTrue('pcntl is required for the parallel delivery test.');
    config(['ipromise.billing.webhook_secret' => 'parallel-secret']);
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $payload = json_encode([
        'event_id' => 'evt-parallel-1',
        'sequence' => 1,
        'occurred_at' => now()->toIso8601String(),
        'profile_id' => $profile->getKey(),
        'tier' => 'plus',
        'status' => 'active',
        'current_period_ends_at' => now()->addDays(30)->toIso8601String(),
        'provider_reference' => 'sub_parallel',
    ], JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', $payload, 'parallel-secret');

    DB::commit();

    $resultFiles = [];
    $pids = [];
    for ($child = 0; $child < 2; $child++) {
        $resultFile = tempnam(sys_get_temp_dir(), 'billing-child');
        $resultFiles[] = $resultFile;
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                DB::purge();
                $request = Request::create('/webhooks/billing', 'POST', [], [], [], ['HTTP_X_BILLING_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $payload);
                $response = app()->call([app(BillingWebhookController::class), 'store'], ['request' => $request]);
                file_put_contents($resultFile, $response->getContent());
                exit(0);
            } catch (Throwable $exception) {
                file_put_contents($resultFile, $exception::class.': '.$exception->getMessage());
                exit(3);
            }
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
        $childOutput = implode(' | ', array_map(static fn (string $file): string => (string) @file_get_contents($file), $resultFiles));
        expect(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0)->toBeTrue($childOutput);
    }

    $results = array_map(static fn (string $file): string => (string) file_get_contents($file), $resultFiles);
    foreach ($resultFiles as $file) {
        @unlink($file);
    }
    expect(collect($results)->every(fn (string $result): bool => str_contains($result, 'applied') || str_contains($result, 'duplicate')))->toBeTrue()
        ->and($profile->activityEntries()->where('action', 'profile_entitlement_set')->count())->toBe(1);
});

test('share verification rotates the session only on success and grants no access on failure', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $record = closurePromise($owner);
    $party = $record->counterparties()->firstOrFail();
    PartyContact::query()->create([
        'party_id' => $party->getKey(),
        'label' => 'email',
        'value' => 'rotation@example.test',
        'is_primary' => true,
        'created_by' => $owner->getKey(),
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $party->getKey()]))['share'];

    app(RequestShareVerification::class)->handle($share);
    $code = null;
    $walk = static function (mixed $value) use (&$walk, &$code): void {
        if ($value instanceof ShareVerificationCode) {
            $code = $value->code;

            return;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $walk($item);
            }
        }
    };
    $walk(Notification::sentNotifications());
    expect($code)->not->toBeNull();

    $sessionIdBeforeFailure = session()->getId();
    expect(fn () => app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => '000000'])))
        ->toThrow(ValidationException::class)
        ->and(session()->getId())->toBe($sessionIdBeforeFailure)
        ->and(session('record_share_verified.'.$share->getKey()))->toBeNull();

    app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => (string) $code]));

    expect(session()->getId())->not->toBe($sessionIdBeforeFailure)
        ->and(session('record_share_verified.'.$share->getKey()))->not->toBeNull();
});
