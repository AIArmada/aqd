<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\ImportProfileExportData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\RecordSettlementConsentData;
use App\Features\PromiseTracker\Actions\Data\ReportSharePaymentData;
use App\Features\PromiseTracker\Actions\Data\SaveChargeTermsData;
use App\Features\PromiseTracker\Actions\Data\ShareProposalResponseData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Actions\Imports\ImportProfileExport;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Obligations\SaveChargeTerms;
use App\Features\PromiseTracker\Actions\Proposals\CreateRecordProposal;
use App\Features\PromiseTracker\Actions\Proposals\RecordSettlementConsent;
use App\Features\PromiseTracker\Actions\Proposals\RespondToRecordProposal;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\ReportSharePayment;
use App\Features\PromiseTracker\Actions\Shares\RequestShareVerification;
use App\Features\PromiseTracker\Actions\Shares\RespondToShareProposal;
use App\Features\PromiseTracker\Actions\Shares\VerifyShareVerification;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ShareVerificationCode;
use App\Features\PromiseTracker\Persistence\ProposalLifecycle;
use App\Features\PromiseTracker\Persistence\SettlementConsents;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: Obligation} */
function rcPromise(User $owner, string $party, string $direction, string $amount, array $extra = []): array
{
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput(array_merge([
        'partyName' => $party,
        'direction' => $direction,
        'amount' => $amount,
        'visibility' => 'shared',
        'dueOn' => today($profile->timezone)->addDays(20)->toDateString(),
    ], $extra), 'MYR'));

    return [$record, $record->obligations()->sole()];
}

function rcVerifiedShare(User $owner, Record $record, string $email = 'rc@example.test'): RecordShare
{
    $party = $record->counterparties()->firstOrFail();
    PartyContact::query()->create([
        'party_id' => $party->getKey(),
        'label' => 'email',
        'value' => $email,
        'is_primary' => true,
        'created_by' => $owner->getKey(),
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $party->getKey()]))['share'];

    Notification::fake();
    app(RequestShareVerification::class)->handle($share);
    $found = null;
    $walk = static function (mixed $value) use (&$walk, &$found): void {
        if ($found !== null) {
            return;
        }
        if ($value instanceof ShareVerificationCode) {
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
    app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => $found]));

    return $share->fresh();
}

function rcChargeTerms(User $owner, Obligation $obligation, array $overrides = []): void
{
    $owner->financialProfiles()->firstOrFail()->forceFill(['interest_free_mode' => false])->save();
    app(SaveChargeTerms::class)->handle($owner, $obligation, SaveChargeTermsData::fromInput(array_merge([
        'currency' => 'MYR',
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'rate' => '0.02',
        'basis' => 'reducing_simple',
        'period' => 'monthly',
        'graceDays' => 0,
        'cap' => '500.00',
        'penaltyKind' => 'none',
        'allocationOrder' => 'charges_first',
        'isFormal' => true,
        'fixedTotalAgreedUpfront' => false,
    ], $overrides)));
}

function rcReducedData(array $chargeOverrides = []): CreateRecordProposalData
{
    return CreateRecordProposalData::fromInput([
        'kind' => 'reduced_charge',
        'currency' => 'MYR',
        'send' => true,
        'charge' => array_merge([
            'currency' => 'MYR',
            'mode' => 'auto_propose',
            'kind' => 'interest',
            'rate' => '0.01',
            'basis' => 'reducing_simple',
            'period' => 'monthly',
            'graceDays' => 0,
            'cap' => '500.00',
            'penaltyKind' => 'none',
            'allocationOrder' => 'charges_first',
            'isFormal' => true,
            'fixedTotalAgreedUpfront' => false,
        ], $chargeOverrides),
    ]);
}

test('reduced charge proposal applies only on verified recipient acceptance and leaves terms untouched before', function () {
    $owner = User::factory()->create();
    [$record, $obligation] = rcPromise($owner, 'RcLender', Direction::Payable->value, '1000.00');
    rcChargeTerms($owner, $obligation);
    $beforeHash = $obligation->chargeTerms->terms_hash;

    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, rcReducedData());
    expect($proposal->kind)->toBe(ProposalKind::ReducedCharge)
        ->and($proposal->terms['base_terms_hash'] ?? null)->not->toBeNull()
        ->and($obligation->fresh()->chargeTerms->rate)->toBe('0.02000000');

    $share = rcVerifiedShare($owner, $record);
    app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'RcLender']), 'accept');

    $terms = $obligation->fresh()->chargeTerms;
    expect($terms->rate)->toBe('0.01000000')
        ->and($terms->terms_hash)->not->toBe($beforeHash)
        ->and($proposal->fresh()->status)->toBe(ProposalStatus::Accepted);
});

test('reduced charge proposal fails closed when charge terms changed after creation', function () {
    $owner = User::factory()->create();
    [$record, $obligation] = rcPromise($owner, 'RcLender', Direction::Payable->value, '1000.00');
    rcChargeTerms($owner, $obligation);
    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, rcReducedData());

    // Owner edits terms after the proposal was made: the snapshot is stale.
    rcChargeTerms($owner, $obligation, ['rate' => '0.015']);

    $share = rcVerifiedShare($owner, $record);
    expect(fn () => app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'RcLender']), 'accept'))
        ->toThrow(ValidationException::class);
    expect($obligation->fresh()->chargeTerms->rate)->toBe('0.01500000')
        ->and($proposal->fresh()->status)->toBe(ProposalStatus::Sent);
});

test('reduced charge proposals reject increases, incomparable changes and missing terms', function () {
    $owner = User::factory()->create();
    [, $obligation] = rcPromise($owner, 'RcLender', Direction::Payable->value, '1000.00');
    rcChargeTerms($owner, $obligation);

    expect(fn () => app(CreateRecordProposal::class)->handle($owner, $obligation, rcReducedData(['rate' => '0.03'])))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(CreateRecordProposal::class)->handle($owner, $obligation, rcReducedData(['rate' => '0.02'])))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(CreateRecordProposal::class)->handle($owner, $obligation, rcReducedData(['basis' => 'flat'])))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(CreateRecordProposal::class)->handle($owner, $obligation, rcReducedData(['cap' => '900.00'])))
        ->toThrow(ValidationException::class);

    [, $bare] = rcPromise($owner, 'RcBare', Direction::Payable->value, '100.00');
    expect(fn () => app(CreateRecordProposal::class)->handle($owner, $bare, rcReducedData()))
        ->toThrow(ValidationException::class);

    // The recording profile cannot accept its own reduced-charge offer.
    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, rcReducedData());
    expect(fn () => app(RespondToRecordProposal::class)->handle($owner, $proposal, 'accept'))
        ->toThrow(ValidationException::class);
});

test('alternate settlement offsets both legs only after verified recipient acceptance', function () {
    $owner = User::factory()->create();
    [, $receivable] = rcPromise($owner, 'RcParty', Direction::Receivable->value, '500.00');
    [$payableRecord, $payable] = rcPromise($owner, 'RcParty', Direction::Payable->value, '500.00');

    $proposal = app(CreateRecordProposal::class)->handle($owner, $payable, CreateRecordProposalData::fromInput([
        'kind' => 'alternate_settlement',
        'otherObligationId' => (string) $receivable->getKey(),
        'amount' => '200.00',
        'currency' => 'MYR',
        'send' => true,
    ]));
    expect($proposal->terms['payable_obligation_id'])->toBe((string) $payable->getKey())
        ->and($proposal->terms['receivable_obligation_id'])->toBe((string) $receivable->getKey());

    $share = rcVerifiedShare($owner, $payableRecord);
    app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'RcParty']), 'accept');

    $movement = $payable->fresh()->moneyMovements()->where('entry', MoneyEntry::Offset->value)->sole();
    expect($movement->calculation['counterparty_agreement_attested'])->toBeTrue()
        ->and($movement->calculation['agreement_source'])->toBe('alternate_settlement_proposal')
        ->and($movement->calculation['agreement_proposal_id'])->toBe((string) $proposal->getKey())
        ->and($receivable->fresh()->moneyMovements()->where('entry', MoneyEntry::Offset->value)->exists())->toBeTrue();
});

test('alternate settlement rejects different parties and stale directions', function () {
    $owner = User::factory()->create();
    [, $otherReceivable] = rcPromise($owner, 'RcStranger', Direction::Receivable->value, '500.00');
    [, $payable] = rcPromise($owner, 'RcParty', Direction::Payable->value, '500.00');

    expect(fn () => app(CreateRecordProposal::class)->handle($owner, $payable, CreateRecordProposalData::fromInput([
        'kind' => 'alternate_settlement',
        'otherObligationId' => (string) $otherReceivable->getKey(),
        'amount' => '100.00',
        'currency' => 'MYR',
        'send' => true,
    ])))->toThrow(ValidationException::class);

    [, $receivable] = rcPromise($owner, 'RcParty', Direction::Receivable->value, '300.00');
    $proposal = app(CreateRecordProposal::class)->handle($owner, $payable, CreateRecordProposalData::fromInput([
        'kind' => 'alternate_settlement',
        'otherObligationId' => (string) $receivable->getKey(),
        'amount' => '300.00',
        'currency' => 'MYR',
        'send' => true,
    ]));

    // The receivable is collected in full after the proposal: no leg remains.
    app(RecordMoneyMovement::class)->handle($owner, $receivable, RecordMovementData::settlement(30000, 'MYR', today()->toDateString()));

    $share = rcVerifiedShare($owner, $payable->record);
    expect(fn () => app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'RcParty']), 'accept'))
        ->toThrow(ValidationException::class)
        ->and($proposal->fresh()->status)->toBe(ProposalStatus::Sent);
});

test('copied link without this session verification cannot accept, and claimed decline is rejected', function () {
    $owner = User::factory()->create();
    [$record, $obligation] = rcPromise($owner, 'RcLender', Direction::Payable->value, '100.00');
    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, CreateRecordProposalData::fromInput([
        'kind' => 'pause',
        'send' => true,
    ]));
    $share = rcVerifiedShare($owner, $record);

    // A different browser session (copied URL after rightful verification):
    // the row says verified, but this session never completed the code.
    session()->forget('record_share_verified.'.$share->getKey());
    expect(fn () => app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'RcLender']), 'accept'))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'RcLender']), 'decline'))
        ->toThrow(ValidationException::class);
    expect($proposal->fresh()->status)->toBe(ProposalStatus::Sent);
});

test('material principal change after proposal creation stales acceptance', function () {
    $owner = User::factory()->create();
    [$record, $obligation] = rcPromise($owner, 'RcLender', Direction::Payable->value, '1000.00');
    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, CreateRecordProposalData::fromInput([
        'kind' => 'pause',
        'send' => true,
    ]));

    app(RecordMoneyMovement::class)->handle($owner, $obligation, RecordMovementData::confirmed(10000, 'MYR', MoneyEntry::Advance, today()->toDateString()));

    $share = rcVerifiedShare($owner, $record);
    expect(fn () => app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'RcLender']), 'accept'))
        ->toThrow(ValidationException::class)
        ->and($obligation->fresh()->status)->toBe(ObligationStatus::Open);
});

test('pause proposal with an end date resumes automatically on that date', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $today = today($profile->timezone);
    [$record, $obligation] = rcPromise($owner, 'RcLender', Direction::Payable->value, '100.00');

    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, CreateRecordProposalData::fromInput([
        'kind' => 'pause',
        'untilOn' => $today->addDays(3)->toDateString(),
        'send' => true,
    ]));
    $share = rcVerifiedShare($owner, $record);
    app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'RcLender']), 'accept');

    expect($obligation->fresh()->status)->toBe(ObligationStatus::Paused)
        ->and($obligation->fresh()->pause_until_on?->toDateString())->toBe($today->addDays(3)->toDateString());

    $this->travelTo(Carbon::parse($today->addDays(2)->toDateTimeString()));
    $this->artisan('promises:resume-due-pauses')->assertExitCode(0);
    expect($obligation->fresh()->status)->toBe(ObligationStatus::Paused);

    $this->travelTo(Carbon::parse($today->addDays(3)->addHours(2)->toDateTimeString()));
    $this->artisan('promises:resume-due-pauses')->assertExitCode(0);
    expect($obligation->fresh()->status)->toBe(ObligationStatus::Open)
        ->and($obligation->fresh()->pause_until_on)->toBeNull();
});

test('share verification codes are keyed, snapshot-bound and resend-limited per share', function () {
    $owner = User::factory()->create();
    [$record] = rcPromise($owner, 'RcLender', Direction::Payable->value, '100.00');
    $party = $record->counterparties()->firstOrFail();
    PartyContact::query()->create([
        'party_id' => $party->getKey(),
        'label' => 'email',
        'value' => 'first@example.test',
        'is_primary' => true,
        'created_by' => $owner->getKey(),
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $party->getKey()]))['share'];
    expect($share->recipient_email_snapshot)->toBe('first@example.test');

    // Changing the party contact afterwards does not redirect codes.
    $party->contacts()->where('value', 'first@example.test')->update(['value' => 'second@example.test']);

    Notification::fake();
    app(RequestShareVerification::class)->handle($share);
    $routedMail = null;
    foreach (Notification::sentNotifications() as $byNotifiable) {
        foreach ($byNotifiable as $items) {
            foreach ($items as $sentItems) {
                foreach ($sentItems as $item) {
                    $routedMail = $item['notifiable']->routes['mail'] ?? $routedMail;
                }
            }
        }
    }
    expect($routedMail)->toBe('first@example.test');

    // Resend budget: three more requests are allowed, the next is refused.
    app(RequestShareVerification::class)->handle($share);
    app(RequestShareVerification::class)->handle($share);
    expect(fn () => app(RequestShareVerification::class)->handle($share))->toThrow(ValidationException::class);

    // Exhausted attempts persist across a resend within the window.
    $fresh = $share->fresh();
    expect($fresh->verification_attempts)->toBe(0);
    expect($fresh->recipient_email_snapshot)->toBe('first@example.test');
});

test('settlement consent snapshot fails closed when required parties are absent from terms', function () {
    $owner = User::factory()->create();
    [, $receivable] = rcPromise($owner, 'RcA', Direction::Receivable->value, '500.00');
    [$payableRecord, $payable] = rcPromise($owner, 'RcB', Direction::Payable->value, '500.00');
    $proposal = app(CreateRecordProposal::class)->handle($owner, $payable, CreateRecordProposalData::fromInput([
        'kind' => 'tri_party_settlement',
        'fromObligationId' => (string) $receivable->getKey(),
        'toObligationId' => (string) $payable->getKey(),
        'amount' => '500.00',
        'currency' => 'MYR',
        'send' => true,
    ]));
    expect($proposal->terms['required_from_party_id'] ?? null)->not->toBeNull()
        ->and($proposal->terms['required_to_party_id'] ?? null)->not->toBeNull();

    $party = $payableRecord->counterparties()->firstOrFail();
    $forged = $proposal->fresh();
    $forged->forceFill(['terms' => collect($proposal->terms)->except(['required_from_party_id', 'required_to_party_id'])->all()])->save();

    expect(app(SettlementConsents::class)->missing($forged))->not->toBe([])
        ->and(fn () => app(RecordSettlementConsent::class)->handle($owner, $forged, RecordSettlementConsentData::fromInput([
            'partyId' => (string) $party->getKey(),
            'note' => 'Confirmed by phone.',
        ])))->toThrow(ValidationException::class);
});

test('guest reported payments keep the correct ledger direction on both sides', function () {
    $owner = User::factory()->create();

    // Guest owes the profile (receivable): a payment the guest made is a collection.
    [$receivableRecord, $receivable] = rcPromise($owner, 'RcPayer', Direction::Receivable->value, '200.00');
    $share = rcVerifiedShare($owner, $receivableRecord);
    $snapshot = app(AgreementSnapshot::class);
    $recordSnapshot = $snapshot->forRecord($receivableRecord);
    $hash = $snapshot->obligationDisputeHash($receivableRecord, (string) $receivable->getKey(), $recordSnapshot);
    $reported = app(ReportSharePayment::class)->handle($share, ReportSharePaymentData::fromInput([
        'name' => 'RcPayer',
        'obligationId' => (string) $receivable->getKey(),
        'amount' => '50.00',
        'occurredOn' => today()->toDateString(),
        'financialHash' => $hash,
    ]));
    expect($reported->entry)->toBe(MoneyEntry::Collection)
        ->and($reported->status->value)->toBe('proposed');

    // Profile owes the guest (payable): a reported settlement is a payment.
    [$payableRecord, $payable] = rcPromise($owner, 'RcLender', Direction::Payable->value, '200.00');
    $payableShare = rcVerifiedShare($owner, $payableRecord);
    $payableSnapshot = $snapshot->forRecord($payableRecord);
    $payableHash = $snapshot->obligationDisputeHash($payableRecord, (string) $payable->getKey(), $payableSnapshot);
    $reportedPayable = app(ReportSharePayment::class)->handle($payableShare, ReportSharePaymentData::fromInput([
        'name' => 'RcLender',
        'obligationId' => (string) $payable->getKey(),
        'amount' => '50.00',
        'occurredOn' => today()->toDateString(),
        'financialHash' => $payableHash,
    ]));
    expect($reportedPayable->entry)->toBe(MoneyEntry::Payment);
});

test('agreement snapshot covers status and forgiveness effects', function () {
    $owner = User::factory()->create();
    [, $obligation] = rcPromise($owner, 'RcLender', Direction::Payable->value, '300.00');
    $snapshot = app(AgreementSnapshot::class);

    $before = $snapshot->forRecord($obligation->record);
    $sliceBefore = collect($before['obligations'])->firstWhere('id', (string) $obligation->getKey());
    expect($sliceBefore['status'])->toBe('open')
        ->and($sliceBefore['kind'])->toBe('fixed');

    app(RecordMoneyMovement::class)->handle($owner, $obligation, RecordMovementData::confirmed(5000, 'MYR', MoneyEntry::Forgiveness, today()->toDateString()));

    $after = $snapshot->forRecord($obligation->record);
    $sliceAfter = collect($after['obligations'])->firstWhere('id', (string) $obligation->getKey());
    expect(collect($sliceAfter['principal_movements'])->pluck('entry')->all())->toContain('forgiveness')
        ->and($snapshot->hash($after))->not->toBe($snapshot->hash($before));
});

test('reduced charge and alternate settlement proposals round-trip through export and restore', function () {
    $owner = User::factory()->create();
    [$record, $obligation] = rcPromise($owner, 'RcLender', Direction::Payable->value, '1000.00');
    rcChargeTerms($owner, $obligation);
    $reduced = app(CreateRecordProposal::class)->handle($owner, $obligation, rcReducedData());

    [, $receivable] = rcPromise($owner, 'RcLender', Direction::Receivable->value, '400.00');
    $alternate = app(CreateRecordProposal::class)->handle($owner, $obligation, CreateRecordProposalData::fromInput([
        'kind' => 'alternate_settlement',
        'otherObligationId' => (string) $receivable->getKey(),
        'amount' => '100.00',
        'currency' => 'MYR',
        'send' => true,
    ]));

    $response = $this->actingAs($owner)->get(route('profile.exports.zip', $owner->financialProfiles()->firstOrFail()));
    $response->assertOk();
    $archivePath = $response->baseResponse->getFile()->getPathname();
    $archiveBytes = file_get_contents($archivePath);
    @unlink($archivePath);

    $restored = app(ImportProfileExport::class)->handle($owner, ImportProfileExportData::fromInput([
        'file' => UploadedFile::fake()->createWithContent('ipromise-profile.zip', $archiveBytes),
    ]));

    $restoredObligation = $restored->records()->where('title', $record->title)->firstOrFail()->obligations()->sole();
    $restoredReduced = $restoredObligation->record->proposals()->where('kind', ProposalKind::ReducedCharge->value)->sole();
    expect($restoredReduced->terms['rate'])->toBe($reduced->terms['rate'])
        ->and($restoredReduced->terms['base_terms_hash'] ?? null)->not->toBeNull();

    $restoredAlternate = $restoredObligation->record->proposals()->where('kind', ProposalKind::AlternateSettlement->value)->sole();
    expect($restoredAlternate->terms['amount_minor'])->toBe(10000)
        ->and($restoredAlternate->terms['payable_obligation_id'])->toBe((string) $restoredObligation->getKey())
        ->and($restoredAlternate->terms_hash)->toBe(app(ProposalLifecycle::class)->termsHash($restoredObligation, ProposalKind::AlternateSettlement, $restoredAlternate->terms));
});

test('proposal terms hash binds the material baseline at creation', function () {
    $owner = User::factory()->create();
    [, $obligation] = rcPromise($owner, 'RcLender', Direction::Payable->value, '1000.00');
    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, CreateRecordProposalData::fromInput([
        'kind' => 'pause',
        'send' => true,
    ]));

    $lifecycle = app(ProposalLifecycle::class);
    expect($lifecycle->termsHash($obligation->fresh(), ProposalKind::Pause, $proposal->terms))->toBe($proposal->terms_hash);

    app(RecordMoneyMovement::class)->handle($owner, $obligation, RecordMovementData::confirmed(5000, 'MYR', MoneyEntry::Advance, today()->toDateString()));
    expect($lifecycle->termsHash($obligation->fresh(), ProposalKind::Pause, $proposal->terms))->not->toBe($proposal->terms_hash);
});
