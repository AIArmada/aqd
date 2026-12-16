<?php

use App\Features\PromiseTracker\Actions\Continuity\DecryptHandoverPackage;
use App\Features\PromiseTracker\Actions\Continuity\ExportEncryptedHandover;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Records\SetRecordHandoverDisclosure;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

pest()->use(RefreshDatabase::class);

function handoverExportPayload(User $owner): array
{
    $profile = $owner->financialProfiles()->firstOrFail();
    $result = app(ExportEncryptedHandover::class)->handle($owner, $profile, 'correct horse battery staple');

    return app(DecryptHandoverPackage::class)->handle($result['contents'], 'correct horse battery staple');
}

test('handover package carries complete mixed records with proposed movements distinguished and selective evidence', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    $marked = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Mixed Handover Party',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'dueOn' => today()->addDays(5)->toDateString(),
    ], 'MYR'));
    $marked->forceFill(['note' => 'HANDOVER-PRIVATE-NOTE'])->save();
    app(SetRecordHandoverDisclosure::class)->handle($owner, $marked, true);
    $moneyObligation = $marked->obligations()->sole();

    MoneyMovement::factory()->for($moneyObligation)->create([
        'entry' => 'payment',
        'amount_minor' => 700,
        'currency' => 'MYR',
        'status' => MovementStatus::Proposed,
        'recorded_by' => $owner->getKey(),
    ]);
    MoneyMovement::factory()->for($moneyObligation)->create([
        'entry' => 'payment',
        'amount_minor' => 300,
        'currency' => 'MYR',
        'status' => MovementStatus::Voided,
        'void_reason' => 'Recorded in error',
        'recorded_by' => $owner->getKey(),
    ]);
    Instalment::factory()->for($moneyObligation)->create([
        'sequence' => 1,
        'due_on' => today()->addDays(5),
        'amount_minor' => 5000,
        'currency' => 'MYR',
        'paid_minor' => 1200,
    ]);
    Reminder::factory()->for($moneyObligation)->create(['created_by' => $owner->getKey()]);

    $quantityRecord = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Quantity Handover Party',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Quantity->value,
        'quantityName' => 'Boxes',
        'quantityTotal' => '4',
        'quantityUnit' => 'boxes',
    ], 'MYR'));
    app(SetRecordHandoverDisclosure::class)->handle($owner, $quantityRecord, true);
    $quantityObligation = $quantityRecord->obligations()->sole();
    QuantityReturn::factory()->for($quantityObligation)->create([
        'quantity' => '1.0000',
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $owner->getKey(),
    ]);
    QuantityReturn::factory()->for($quantityObligation)->create([
        'quantity' => '1.0000',
        'status' => MovementStatus::Voided,
        'void_reason' => 'Wrong count',
        'recorded_by' => $owner->getKey(),
    ]);

    $commitmentRecord = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Commitment Handover Party',
        'direction' => Direction::Receivable->value,
        'subjectType' => SubjectType::Commitment->value,
        'doneCriteria' => 'Deliver the documents',
    ], 'MYR'));
    app(SetRecordHandoverDisclosure::class)->handle($owner, $commitmentRecord, true);
    $commitmentObligation = $commitmentRecord->obligations()->sole();
    $commitmentObligation->commitmentSubject->forceFill([
        'completed_at' => now()->subDay(),
        'completion_note' => 'Delivered on time',
    ])->save();

    $unmarked = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Unmarked Handover Party',
        'direction' => Direction::Payable->value,
        'amount' => '999.00',
    ], 'MYR'));

    Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $marked->getMorphClass(),
        'attachable_id' => $marked->getKey(),
        'recorded_by' => $owner->getKey(),
        'original_name' => 'marked-record-evidence.pdf',
        'category' => 'agreement',
        'is_shared' => true,
        'quarantine_status' => QuarantineStatus::ScanClean,
        'link_url' => 'https://example.test/marked',
        'disk_path' => null,
    ]);
    Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $moneyObligation->getMorphClass(),
        'attachable_id' => $moneyObligation->getKey(),
        'recorded_by' => $owner->getKey(),
        'original_name' => 'pending-scan-evidence.pdf',
        'category' => 'receipt',
        'is_shared' => true,
        'quarantine_status' => QuarantineStatus::Pending,
        'link_url' => null,
        'disk_path' => 'attachments/pending.pdf',
    ]);
    Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $unmarked->getMorphClass(),
        'attachable_id' => $unmarked->getKey(),
        'recorded_by' => $owner->getKey(),
        'original_name' => 'unmarked-evidence.pdf',
        'category' => 'agreement',
        'is_shared' => true,
        'quarantine_status' => QuarantineStatus::ScanClean,
        'link_url' => 'https://example.test/unmarked',
        'disk_path' => null,
    ]);

    TrustedContact::factory()->create([
        'financial_profile_id' => $profile->getKey(),
        'name' => 'Current Contact',
        'email' => 'current@example.test',
        'status' => TrustedContactStatus::Nominated,
    ]);
    TrustedContact::factory()->create([
        'financial_profile_id' => $profile->getKey(),
        'name' => 'Revoked Contact',
        'email' => 'revoked@example.test',
        'status' => TrustedContactStatus::Revoked,
    ]);

    $payload = handoverExportPayload($owner);
    $encoded = (string) json_encode($payload, JSON_THROW_ON_ERROR);

    expect($payload['disclosure_note'])->toContain('does not transfer')
        ->and($encoded)->toContain('Mixed Handover Party')
        ->toContain('Quantity Handover Party')
        ->toContain('Commitment Handover Party')
        ->not->toContain('Unmarked Handover Party')
        ->not->toContain('HANDOVER-PRIVATE-NOTE')
        ->not->toContain('Revoked Contact')
        ->not->toContain('revoked@example.test')
        ->toContain('Current Contact');

    $recordsByTitle = collect($payload['records'])->keyBy('title');
    $money = $recordsByTitle['Mixed Handover Party'];
    $moneyObligationRow = $money['obligations'][0];
    $statuses = collect($moneyObligationRow['movements'])->pluck('status')->all();
    expect($statuses)->toContain('proposed')
        ->toContain('confirmed')
        ->toContain('voided')
        ->and($moneyObligationRow['instalments'][0]['paid_minor'])->toBe(1200)
        ->and($moneyObligationRow['reminders'])->toHaveCount(1)
        ->and($money['evidence'])->toHaveCount(1)
        ->and($money['evidence'][0]['parent'])->toBe('record')
        ->and($moneyObligationRow['evidence'])->toBeEmpty();

    $quantityRow = $recordsByTitle['Quantity Handover Party']['obligations'][0];
    expect($quantityRow['subject_type'])->toBe('quantity')
        ->and($quantityRow['quantity_subject']['name'])->toBe('Boxes')
        ->and(collect($quantityRow['returns'])->pluck('status')->all())->toContain('confirmed', 'voided');

    $commitmentRow = $recordsByTitle['Commitment Handover Party']['obligations'][0];
    expect($commitmentRow['subject_type'])->toBe('commitment')
        ->and($commitmentRow['commitment_subject']['done_criteria'])->toBe('Deliver the documents')
        ->and($commitmentRow['commitment_subject']['completed_at'])->not->toBeNull();
});

test('handover trusted contacts survive name-ordered lazy iteration beyond one chunk', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    $rows = [];
    for ($index = 249; $index >= 0; $index--) {
        $rows[] = [
            'id' => (string) Str::uuid(),
            'financial_profile_id' => $profile->getKey(),
            'nominated_by' => $owner->getKey(),
            'name' => sprintf('Contact %03d', $index),
            'email' => sprintf('contact%03d@example.test', $index),
            'status' => TrustedContactStatus::Nominated->value,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('trusted_contacts')->insert($chunk);
    }

    $payload = handoverExportPayload($owner);
    expect($payload['trusted_contacts'])->toHaveCount(250)
        ->and($payload['trusted_contacts'][0]['name'])->toBe('Contact 000')
        ->and($payload['trusted_contacts'][249]['name'])->toBe('Contact 249');
});

test('handover export omits everything when no record is marked', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Nothing Marked',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));

    $payload = handoverExportPayload($owner);
    expect($payload['records'])->toBe([]);
});

test('handover package exposes trusted contact email only while verification review is current', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    TrustedContact::factory()->create([
        'financial_profile_id' => $profile->getKey(),
        'name' => 'Verified Current',
        'email' => 'verified-current@example.test',
        'status' => TrustedContactStatus::Verified,
        'verified_at' => now()->subDay(),
        'last_reviewed_at' => now()->subDay(),
        'review_due_at' => now()->addDays(180),
    ]);
    TrustedContact::factory()->create([
        'financial_profile_id' => $profile->getKey(),
        'name' => 'Verified Expired Review',
        'email' => 'verified-expired@example.test',
        'status' => TrustedContactStatus::Verified,
        'verified_at' => now()->subYear(),
        'last_reviewed_at' => now()->subYear(),
        'review_due_at' => now()->subDay(),
    ]);
    TrustedContact::factory()->create([
        'financial_profile_id' => $profile->getKey(),
        'name' => 'Nominated Only',
        'email' => 'nominated-only@example.test',
        'status' => TrustedContactStatus::Nominated,
        'review_due_at' => now()->addDays(30),
    ]);

    $payload = handoverExportPayload($owner);
    $contacts = collect($payload['trusted_contacts'])->keyBy('name');
    $encoded = (string) json_encode($payload, JSON_THROW_ON_ERROR);

    expect($contacts->get('Verified Current')['email'])->toBe('verified-current@example.test')
        ->and($contacts->get('Verified Expired Review')['email'])->toBeNull()
        ->and($contacts->get('Nominated Only')['email'])->toBeNull()
        ->and($encoded)->not->toContain('verified-expired@example.test')
        ->and($encoded)->not->toContain('nominated-only@example.test');
});
