<?php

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
use App\Features\PromiseTracker\Actions\Data\LegacyAccessRequestData;
use App\Features\PromiseTracker\Actions\Data\NominateTrustedContactData;
use App\Features\PromiseTracker\Actions\Data\ReportSharePaymentData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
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
use App\Features\PromiseTracker\EntryPoints\Livewire\Imports\Index as ImportsIndex;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ContinuityVerificationCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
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

    $this->post(route('legacy.verify', ['request' => $request->getKey()]), ['code' => legacyOtpCode()])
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
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput([]))['share'];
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
    $report((string) $second->getKey(), 'SHARED-REF-1');
    expect($first->verification_level)->toBe(VerificationLevel::Reported);

    $reconciliation = app(PaymentReconciliation::class)->forProfile($record->profile, $owner);
    expect($reconciliation['awaiting_confirmation'])->toHaveCount(2)
        ->and(collect($reconciliation['duplicate_references'])->firstWhere('source_reference', 'SHARED-REF-1')['count'] ?? null)->toBe(2);

    Livewire::actingAs($owner)
        ->test(ImportsIndex::class, ['profile' => $record->profile])
        ->call('confirmMovement', $first->getKey());

    expect($first->fresh()->status)->toBe(MovementStatus::Confirmed)
        ->and($first->fresh()->verification_level)->toBe(VerificationLevel::MutuallyConfirmed);
});
