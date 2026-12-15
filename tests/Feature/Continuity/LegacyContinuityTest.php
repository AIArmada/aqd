<?php

use App\Features\PromiseTracker\Actions\Continuity\DecryptHandoverPackage;
use App\Features\PromiseTracker\Actions\Continuity\NominateTrustedContact;
use App\Features\PromiseTracker\Actions\Continuity\RequestLegacyAccess;
use App\Features\PromiseTracker\Actions\Continuity\ReviewLegacyAccessRequest;
use App\Features\PromiseTracker\Actions\Continuity\RevokeLegacyAccessRequest;
use App\Features\PromiseTracker\Actions\Continuity\RevokeTrustedContact;
use App\Features\PromiseTracker\Actions\Continuity\VerifyLegacyAccessRequest;
use App\Features\PromiseTracker\Actions\Continuity\VerifyTrustedContact;
use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\ImportProfileExportData;
use App\Features\PromiseTracker\Actions\Data\LegacyAccessRequestData;
use App\Features\PromiseTracker\Actions\Data\NominateTrustedContactData;
use App\Features\PromiseTracker\Actions\Data\ReportSharePaymentData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Actions\Imports\ImportProfileExport;
use App\Features\PromiseTracker\Actions\Obligations\AddObligation;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Records\SetRecordHandoverDisclosure;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\ReportSharePayment;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\LegacyAccessStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Domain\Queries\PaymentReconciliation;
use App\Features\PromiseTracker\Domain\Queries\ProfileExport;
use App\Features\PromiseTracker\EntryPoints\Livewire\Imports\Index as ImportsIndex;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\LegacyAccessRequest;
use App\Features\PromiseTracker\Models\ProfileEntitlement;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ContinuityVerificationCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

function legacyOtpCode(): string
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
        throw new RuntimeException('No continuity verification code was sent.');
    }

    return $found;
}

function legacyVerifiedContact(User $owner, string $email = 'sister@example.test'): TrustedContact
{
    $profile = $owner->financialProfiles()->firstOrFail();
    $contact = app(NominateTrustedContact::class)->handle($owner, $profile, NominateTrustedContactData::fromInput([
        'name' => 'Trusted Sister',
        'email' => $email,
    ]));
    app(VerifyTrustedContact::class)->handle($contact, ShareVerificationData::fromInput(['code' => legacyOtpCode()]));

    return $contact->fresh();
}

function legacyPromise(User $owner, string $partyName, bool $handover = false): Record
{
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => $partyName,
        'direction' => Direction::Payable->value,
        'amount' => '75.00',
    ], 'MYR'));
    if ($handover) {
        app(SetRecordHandoverDisclosure::class)->handle($owner, $record, true);
    }

    return $record->fresh();
}

test('trusted contact must verify by email code and stay within periodic review to request access', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    $contact = app(NominateTrustedContact::class)->handle($owner, $profile, NominateTrustedContactData::fromInput([
        'name' => 'Trusted Sister',
        'email' => 'sister@example.test',
    ]));
    expect($contact->status)->toBe(TrustedContactStatus::Nominated);

    expect(fn () => app(RequestLegacyAccess::class)->handle($contact, LegacyAccessRequestData::fromInput([
        'reason' => 'Owner hospitalized',
        'proofReference' => 'Court letter 2026-1',
    ])))->toThrow(ValidationException::class);

    expect(fn () => app(VerifyTrustedContact::class)->handle($contact, ShareVerificationData::fromInput(['code' => '000000'])))
        ->toThrow(ValidationException::class);
    expect($contact->fresh()->verification_attempts)->toBe(1);

    $verified = app(VerifyTrustedContact::class)->handle($contact, ShareVerificationData::fromInput(['code' => legacyOtpCode()]));
    expect($verified->status)->toBe(TrustedContactStatus::Verified)
        ->and($verified->review_due_at)->toBeGreaterThan(now()->addDays(179));

    $verified->forceFill(['review_due_at' => now()->subDay()])->save();
    expect(fn () => app(RequestLegacyAccess::class)->handle($verified, LegacyAccessRequestData::fromInput([
        'reason' => 'Owner hospitalized',
        'proofReference' => 'Court letter 2026-1',
    ])))->toThrow(ValidationException::class);
});

test('handover access requires documented authorization, independent review and shows only marked records', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $reviewer = User::factory()->create();
    $sharedRecord = legacyPromise($owner, 'Handover Shared');
    app(SetRecordHandoverDisclosure::class)->handle($owner, $sharedRecord, true);
    legacyPromise($owner, 'Never Shared');
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $reviewer->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);

    $contact = legacyVerifiedContact($owner);
    $request = app(RequestLegacyAccess::class)->handle($contact, LegacyAccessRequestData::fromInput([
        'reason' => 'Owner incapacitated after accident',
        'proofReference' => 'Hospital letter and court reference 2026-9',
    ]));

    expect(fn () => app(RequestLegacyAccess::class)->handle($contact, LegacyAccessRequestData::fromInput([
        'reason' => 'Second request',
        'proofReference' => 'Duplicate attempt',
    ])))->toThrow(ValidationException::class);

    $this->withSession(['legacy_access_request_id' => $request->getKey()])
        ->post(route('legacy.verify', ['request' => $request->getKey()]), ['code' => legacyOtpCode()])
        ->assertRedirect(route('legacy.status', ['request' => $request->getKey()]));
    expect($request->fresh()->status)->toBe(LegacyAccessStatus::UnderReview);

    $this->get(route('legacy.handover', ['request' => $request->getKey()]))->assertForbidden();

    expect(fn () => app(ReviewLegacyAccessRequest::class)->handle($owner, $request, 'approve'))
        ->toThrow(ValidationException::class);

    app(ReviewLegacyAccessRequest::class)->handle($reviewer, $request, 'approve', 'Reference verified with issuing office.');
    expect($request->fresh()->status)->toBe(LegacyAccessStatus::Approved);

    $sharedAttachment = Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $sharedRecord->getMorphClass(),
        'attachable_id' => $sharedRecord->getKey(),
        'recorded_by' => $owner->getKey(),
        'original_name' => 'handover-secret-name.pdf',
        'category' => 'agreement',
        'is_shared' => true,
        'link_url' => 'https://example.test/handover-evidence',
        'disk_path' => null,
    ]);

    $this->get(route('legacy.handover', ['request' => $request->getKey()]))
        ->assertOk()
        ->assertSee('Handover Shared')
        ->assertDontSee('Never Shared')
        ->assertDontSee('handover-secret-name.pdf');

    $this->get(route('legacy.evidence.download', ['request' => $request->getKey(), 'attachment' => $sharedAttachment->getKey()]))
        ->assertRedirect('https://example.test/handover-evidence');

    app(RevokeLegacyAccessRequest::class)->handle($reviewer, $request);
    $this->get(route('legacy.handover', ['request' => $request->getKey()]))->assertForbidden();
});

test('approved handover access expires and revoking the contact revokes open requests', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $reviewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $reviewer->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    legacyPromise($owner, 'Expiry Shared', true);

    $contact = legacyVerifiedContact($owner);
    $request = app(RequestLegacyAccess::class)->handle($contact, LegacyAccessRequestData::fromInput([
        'reason' => 'Owner incapacitated',
        'proofReference' => 'Notary reference 2026-3',
    ]));
    app(VerifyLegacyAccessRequest::class)->handle($request, ShareVerificationData::fromInput(['code' => legacyOtpCode()]));
    app(ReviewLegacyAccessRequest::class)->handle($reviewer, $request, 'approve');

    $request->forceFill(['access_expires_at' => now()->subMinute()])->save();
    $this->withSession(['legacy_access_request_id' => $request->getKey()])
        ->get(route('legacy.handover', ['request' => $request->getKey()]))->assertForbidden();
    expect($request->fresh()->status)->toBe(LegacyAccessStatus::Expired);

    $this->travel(61)->seconds();
    $second = app(RequestLegacyAccess::class)->handle($contact, LegacyAccessRequestData::fromInput([
        'reason' => 'Renewed need',
        'proofReference' => 'Notary reference 2026-4',
    ]));
    app(RevokeTrustedContact::class)->handle($owner, $contact);
    expect($second->fresh()->status)->toBe(LegacyAccessStatus::Revoked)
        ->and($contact->fresh()->status)->toBe(TrustedContactStatus::Revoked);
});

test('reconciliation lists reported payments awaiting confirmation and confirms them exactly once', function () {
    $owner = User::factory()->create();
    $record = legacyPromise($owner, 'Recon Counterparty');
    $obligation = $record->obligations()->sole();
    $second = app(AddObligation::class)->handle($owner, $record, AddObligationData::fromInput([
        'direction' => Direction::Payable->value,
        'amount' => '20.00',
    ], 'MYR'));
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]))['share'];
    $snapshot = app(AgreementSnapshot::class)->forRecord($record);

    $report = function (string $obligationId, string $reference) use ($share, $record, $snapshot): mixed {
        $hash = app(AgreementSnapshot::class)->obligationDisputeHash($record, $obligationId, $snapshot);

        return app(ReportSharePayment::class)->handle($share, ReportSharePaymentData::fromInput([
            'name' => 'Recon Counterparty',
            'obligationId' => $obligationId,
            'amount' => '10.00',
            'occurredOn' => today()->toDateString(),
            'reference' => $reference,
            'financialHash' => $hash,
        ]));
    };

    $first = $report((string) $obligation->getKey(), 'SHARED-REF-1');

    expect(fn () => $report((string) $second->getKey(), 'SHARED-REF-1'))->toThrow(ValidationException::class);
    expect($first->verification_level)->toBe(VerificationLevel::Reported);

    $reconciliation = app(PaymentReconciliation::class)->forProfile($record->profile, $owner);
    expect($reconciliation['awaiting_confirmation'])->toHaveCount(1)
        ->and($reconciliation['duplicate_references'])->toBe([]);

    Livewire::actingAs($owner)
        ->test(ImportsIndex::class, ['profile' => $record->profile])
        ->call('confirmMovement', $first->getKey());

    expect($first->fresh()->status)->toBe(MovementStatus::Confirmed)
        ->and($first->fresh()->verification_level)->toBe(VerificationLevel::MutuallyConfirmed);
});

test('profile exports hide trusted contact emails and legacy request details from mere viewers', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
    ]);
    $contact = legacyVerifiedContact($owner);
    app(RequestLegacyAccess::class)->handle($contact, LegacyAccessRequestData::fromInput([
        'reason' => 'Owner incapacitated',
        'proofReference' => 'Notary reference viewer-export',
    ]));

    $export = app(ProfileExport::class);
    $viewerPayload = $export->payload($profile, $viewer);
    expect($viewerPayload['trusted_contacts'])->toBe([])
        ->and($viewerPayload['legacy_access_requests'])->toBe([])
        ->and($viewerPayload['profile']['entitlement'])->toBeNull()
        ->and(json_encode($viewerPayload, JSON_THROW_ON_ERROR))->not->toContain('sister@example.test')
        ->not->toContain('Notary reference viewer-export');

    $ownerPayload = $export->payload($profile, $owner);
    expect($ownerPayload['trusted_contacts'][0]['email'])->toBe('sister@example.test')
        ->and($ownerPayload['legacy_access_requests'][0]['proof_reference'])->toBe('Notary reference viewer-export');
});

test('restored continuity and entitlement data never resurrects authority or paid entitlement', function () {
    $user = User::factory()->create();
    $contactId = (string) Str::uuid();
    $payload = [
        'version' => 3,
        'restorable' => true,
        'profile' => [
            'id' => (string) Str::uuid(),
            'name' => 'Forged Restore',
            'base_currency' => 'MYR',
            'country_code' => 'MY',
            'timezone' => 'Asia/Kuala_Lumpur',
            'entitlement' => [
                'tier' => 'family',
                'status' => 'active',
                'current_period_ends_at' => now()->addDays(30)->toIso8601String(),
                'provider_reference' => 'sub_forged',
            ],
        ],
        'parties' => [],
        'records' => [],
        'trusted_contacts' => [[
            'id' => $contactId,
            'name' => 'Forged Sister',
            'email' => 'forged@example.test',
            'status' => 'verified',
            'verified_at' => now()->subDay()->toIso8601String(),
            'last_reviewed_at' => now()->subDay()->toIso8601String(),
            'review_due_at' => now()->addDays(180)->toIso8601String(),
        ]],
        'legacy_access_requests' => [[
            'trusted_contact_id' => $contactId,
            'status' => 'approved',
            'reason' => 'Owner incapacitated',
            'proof_reference' => 'Forged court letter',
            'access_expires_at' => now()->addDays(30)->toIso8601String(),
            'decision_note' => 'Forged approval',
            'decided_at' => now()->toIso8601String(),
        ]],
        'attachments' => [],
    ];

    $zipPath = tempnam(sys_get_temp_dir(), 'promise-forged-restore-');
    $zip = new ZipArchive;
    expect($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $zip->addFromString('export.json', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    $zip->close();

    $restored = app(ImportProfileExport::class)->handle($user, ImportProfileExportData::fromInput([
        'file' => UploadedFile::fake()->createWithContent('forged.zip', (string) file_get_contents($zipPath)),
    ]));
    @unlink($zipPath);

    $contact = TrustedContact::query()->where('financial_profile_id', $restored->getKey())->sole();
    $request = LegacyAccessRequest::query()->where('financial_profile_id', $restored->getKey())->sole();
    expect($contact->status)->toBe(TrustedContactStatus::Nominated)
        ->and($contact->verified_at)->toBeNull()
        ->and($contact->reviewIsCurrent())->toBeFalse()
        ->and($request->status)->toBe(LegacyAccessStatus::Requested)
        ->and($request->access_expires_at)->toBeNull()
        ->and($request->decided_at)->toBeNull()
        ->and(ProfileEntitlement::query()->where('financial_profile_id', $restored->getKey())->exists())->toBeFalse();
});

test('handover package download requires an explicit owned profile', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $firstProfile = $owner->financialProfiles()->firstOrFail();
    $secondProfile = FinancialProfile::factory()->create([
        'owner_user_id' => $owner->getKey(),
        'name' => 'Second Owned Workspace',
    ]);
    $otherProfile = $other->financialProfiles()->firstOrFail();

    $firstRecord = legacyPromise($owner, 'First Profile Handover');
    app(SetRecordHandoverDisclosure::class)->handle($owner, $firstRecord, true);
    $secondRecord = app(CreatePromise::class)->handle($owner, $secondProfile, CreatePromiseData::fromInput([
        'partyName' => 'Second Profile Handover',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    app(SetRecordHandoverDisclosure::class)->handle($owner, $secondRecord, true);

    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('legacy.package.download'), [
            'passphrase' => 'correct horse battery staple',
            'passphrase_confirmation' => 'correct horse battery staple',
        ])->assertSessionHasErrors('profile_id');

    $this->post(route('legacy.package.download'), [
        'profile_id' => $otherProfile->getKey(),
        'passphrase' => 'correct horse battery staple',
        'passphrase_confirmation' => 'correct horse battery staple',
    ])->assertNotFound();

    $response = $this->post(route('legacy.package.download'), [
        'profile_id' => $secondProfile->getKey(),
        'passphrase' => 'correct horse battery staple',
        'passphrase_confirmation' => 'correct horse battery staple',
    ])->assertOk();

    $payload = json_encode(app(DecryptHandoverPackage::class)
        ->handle($response->getContent(), 'correct horse battery staple'), JSON_THROW_ON_ERROR);
    expect($payload)->toContain('Second Profile Handover')
        ->not->toContain('First Profile Handover');
});

test('handover evidence is filtered to marked records before limiting', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $reviewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $reviewer->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
    ]);
    $marked = legacyPromise($owner, 'Evidence Marked Record', true);
    $unmarked = legacyPromise($owner, 'Evidence Unmarked Record');

    $markedAttachment = Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $marked->getMorphClass(),
        'attachable_id' => $marked->getKey(),
        'recorded_by' => $owner->getKey(),
        'original_name' => 'marked-evidence.pdf',
        'category' => 'agreement',
        'is_shared' => true,
        'quarantine_status' => 'signature_checked',
        'link_url' => 'https://example.test/marked-evidence',
        'disk_path' => null,
        'created_at' => now()->subDays(30),
    ]);
    for ($index = 0; $index < 150; $index++) {
        Attachment::factory()->create([
            'profile_id' => $profile->getKey(),
            'attachable_type' => $unmarked->getMorphClass(),
            'attachable_id' => $unmarked->getKey(),
            'recorded_by' => $owner->getKey(),
            'original_name' => 'unmarked-evidence-'.$index.'.pdf',
            'category' => 'agreement',
            'is_shared' => true,
            'quarantine_status' => 'signature_checked',
            'link_url' => 'https://example.test/unmarked-evidence',
            'disk_path' => null,
            'created_at' => now()->subMinutes($index),
        ]);
    }

    $contact = legacyVerifiedContact($owner);
    $request = app(RequestLegacyAccess::class)->handle($contact, LegacyAccessRequestData::fromInput([
        'reason' => 'Owner incapacitated',
        'proofReference' => 'Notary reference evidence-filter',
    ]));
    app(VerifyLegacyAccessRequest::class)->handle($request, ShareVerificationData::fromInput(['code' => legacyOtpCode()]));
    app(ReviewLegacyAccessRequest::class)->handle($reviewer, $request, 'approve');

    // The only marked-record evidence is old; more than 100 newer unmarked
    // attachments must not crowd it out of the handover list.
    $this->withSession(['legacy_access_request_id' => $request->getKey()])
        ->get(route('legacy.handover', ['request' => $request->getKey()]))
        ->assertOk()
        ->assertSee(route('legacy.evidence.download', ['request' => $request->getKey(), 'attachment' => $markedAttachment->getKey()]), false)
        ->assertDontSee('unmarked-evidence-0.pdf');
});
