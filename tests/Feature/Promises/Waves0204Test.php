<?php

use App\Features\PromiseTracker\Actions\Data\AssignImportRowData;
use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\ReportSharePaymentData;
use App\Features\PromiseTracker\Actions\Data\ShareProposalResponseData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Actions\Imports\AssignImportRow;
use App\Features\PromiseTracker\Actions\Imports\ConfirmImportRow;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureItem;
use App\Features\PromiseTracker\Actions\Money\ConfirmProposedMovement;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Proposals\CreateRecordProposal;
use App\Features\PromiseTracker\Actions\Proposals\RespondToRecordProposal;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\CounterShareProposal;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\ReportSharePayment;
use App\Features\PromiseTracker\Actions\Shares\RequestShareVerification;
use App\Features\PromiseTracker\Actions\Shares\RespondToShareProposal;
use App\Features\PromiseTracker\Actions\Shares\RevokeRecordShare;
use App\Features\PromiseTracker\Actions\Shares\VerifyShareVerification;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Domain\Enums\ShareVerificationLevel;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ShareVerificationCode;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

function wavesPromise(User $owner, string $partyName = 'Amina Binti Ali', string $direction = Direction::Payable->value, string $amount = '100.00', ?string $visibility = null): Record
{
    $profile = $owner->financialProfiles()->firstOrFail();
    $input = [
        'partyName' => $partyName,
        'direction' => $direction,
        'amount' => $amount,
        'dueOn' => today()->addDays(10)->toDateString(),
    ];
    if ($visibility !== null) {
        $input['visibility'] = $visibility;
    }

    return app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput($input, 'MYR'));
}

function wavesVerifiedShare(User $owner, Record $record, string $partyName = 'Amina Binti Ali'): RecordShare
{
    $party = $record->counterparties()->where('display_name', $partyName)->firstOrFail();
    PartyContact::query()->create([
        'party_id' => $party->getKey(),
        'label' => 'email',
        'value' => 'amina@example.test',
        'is_primary' => true,
        'created_by' => $owner->getKey(),
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $party->getKey()]))['share'];

    Notification::fake();
    app(RequestShareVerification::class)->handle($share);
    $code = wavesOtpCode();
    app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => $code]));

    return $share->fresh();
}

function wavesOtpCode(): string
{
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
    if (! is_string($found)) {
        throw new RuntimeException('No verification code notification was sent.');
    }

    return $found;
}

function wavesProposalData(array $overrides): CreateRecordProposalData
{
    return CreateRecordProposalData::fromInput(array_merge(['send' => true, 'expiresInDays' => 14], $overrides));
}

test('guest acceptance requires email verification and applies only after it; claimed name alone cannot accept', function () {
    $owner = User::factory()->create();
    $record = wavesPromise($owner);
    $obligation = $record->obligations()->sole();
    $originalDue = $obligation->due_on->toDateString();

    $shareResult = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $share = $shareResult['share'];
    $party = $record->counterparties()->firstOrFail();
    PartyContact::query()->create(['party_id' => $party->getKey(), 'label' => 'email', 'value' => 'amina@example.test', 'is_primary' => true, 'created_by' => $owner->getKey()]);

    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'due_date_extension',
        'dueOn' => today()->addDays(30)->toDateString(),
    ]));
    $other = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'pause',
    ]));

    expect($obligation->fresh()->due_on->toDateString())->toBe($originalDue)
        ->and($proposal->status)->toBe(ProposalStatus::Sent);

    expect(fn () => app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'accept'))
        ->toThrow(ValidationException::class);
    expect($obligation->fresh()->due_on->toDateString())->toBe($originalDue);

    Notification::fake();
    app(RequestShareVerification::class)->handle($share);
    $code = wavesOtpCode();
    expect(fn () => app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => '000000'])))
        ->toThrow(ValidationException::class);
    app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => $code]));
    expect($share->fresh()->verification_level)->toBe(ShareVerificationLevel::Verified);

    app(RespondToShareProposal::class)->handle($share->fresh(), $proposal, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'accept');

    expect($obligation->fresh()->due_on->toDateString())->toBe(today()->addDays(30)->toDateString())
        ->and($proposal->fresh()->status)->toBe(ProposalStatus::Accepted)
        ->and($other->fresh()->status)->toBe(ProposalStatus::Superseded);

    expect(fn () => app(RespondToShareProposal::class)->handle($share->fresh(), $proposal, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'accept'))
        ->toThrow(ValidationException::class);
});

test('guest counter-proposal supersedes the original and the owner can accept the counter terms', function () {
    $owner = User::factory()->create();
    $record = wavesPromise($owner);
    $obligation = $record->obligations()->sole();
    $share = wavesVerifiedShare($owner, $record);

    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'due_date_extension',
        'dueOn' => today()->addDays(20)->toDateString(),
    ]));

    $counter = app(CounterShareProposal::class)->handle(
        $share,
        $proposal,
        ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']),
        wavesProposalData(['kind' => 'pause']),
    );

    expect($proposal->fresh()->status)->toBe(ProposalStatus::CounterProposed)
        ->and($counter->supersedes_id)->toBe($proposal->getKey())
        ->and($counter->status)->toBe(ProposalStatus::Sent)
        ->and($obligation->fresh()->status)->toBe(ObligationStatus::Open);

    expect(fn () => app(RespondToShareProposal::class)->handle($share, $counter, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'accept'))
        ->toThrow(ValidationException::class);

    app(RespondToRecordProposal::class)->handle($owner, $counter, 'accept');
    expect($obligation->fresh()->status)->toBe(ObligationStatus::Paused)
        ->and($counter->fresh()->status)->toBe(ProposalStatus::Accepted);
});

test('two recipient shares on one record stay bound to their own recipient and proposals', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = wavesPromise($owner);
    $primary = $record->counterparties()->firstOrFail();
    $second = Party::query()->create([
        'profile_id' => $profile->getKey(),
        'private_owner_id' => $primary->private_owner_id,
        'kind' => $primary->kind,
        'display_name' => 'Second Counterparty',
        'status' => $primary->status,
    ]);
    $record->partyLinks()->create(['party_id' => $second->getKey(), 'role' => PartyRole::Counterparty, 'is_primary' => false]);
    $obligation = $record->obligations()->sole();

    $shareA = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $primary->getKey()]))['share'];
    $shareB = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $second->getKey()]))['share'];
    expect($shareA->recipient_party_id)->toBe($primary->getKey())
        ->and($shareB->recipient_party_id)->toBe($second->getKey());

    PartyContact::query()->create(['party_id' => $second->getKey(), 'label' => 'email', 'value' => 'second@example.test', 'is_primary' => true, 'created_by' => $owner->getKey()]);
    Notification::fake();
    app(RequestShareVerification::class)->handle($shareB);
    $code = wavesOtpCode();
    app(VerifyShareVerification::class)->handle($shareB, ShareVerificationData::fromInput(['code' => $code]));

    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'due_date_extension',
        'dueOn' => today()->addDays(25)->toDateString(),
    ]));

    expect(fn () => app(RespondToShareProposal::class)->handle($shareB->fresh(), $proposal, ShareProposalResponseData::fromInput(['name' => 'Second Counterparty']), 'accept'))
        ->toThrow(ValidationException::class);
    expect($proposal->fresh()->status)->toBe(ProposalStatus::Sent);
});

test('simultaneous profile proposals: accepting one supersedes the other and the loser cannot be applied', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $record = wavesPromise($owner, visibility: 'shared');
    $profile = $record->profile;
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $obligation = $record->obligations()->sole();

    $first = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'due_date_extension',
        'dueOn' => today()->addDays(30)->toDateString(),
    ]));
    $second = app(CreateRecordProposal::class)->handle($member, $obligation, wavesProposalData(['kind' => 'pause']));

    expect(fn () => app(RespondToRecordProposal::class)->handle($owner, $first, 'accept'))
        ->toThrow(ValidationException::class);

    // Neither the originator nor another recording-profile member can accept
    // a profile-originated proposal in-account; the invited recipient does.
    $share = wavesVerifiedShare($owner, $record);
    app(RespondToShareProposal::class)->handle($share, $second, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'accept');
    expect($obligation->fresh()->status)->toBe(ObligationStatus::Paused)
        ->and($first->fresh()->status)->toBe(ProposalStatus::Superseded);

    expect(fn () => app(RespondToShareProposal::class)->handle($share, $first, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'accept'))
        ->toThrow(ValidationException::class);
});

test('partial forgiveness acceptance revalidates the balance and rolls back when it no longer fits', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $record = wavesPromise($owner, visibility: 'shared');
    $profile = $record->profile;
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $obligation = $record->obligations()->sole();

    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'partial_forgiveness',
        'amount' => '40.00',
        'currency' => 'MYR',
    ]));

    app(RecordMoneyMovement::class)->handle($owner, $obligation, RecordMovementData::settlement(8000, 'MYR', today($profile->timezone)->toDateString()));

    $share = wavesVerifiedShare($owner, $record);
    expect(fn () => app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'accept'))
        ->toThrow(ValidationException::class);
    expect($proposal->fresh()->status)->toBe(ProposalStatus::Sent)
        ->and($obligation->moneyMovements()->where('entry', 'forgiveness')->exists())->toBeFalse();

    $fitting = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'partial_forgiveness',
        'amount' => '20.00',
        'currency' => 'MYR',
    ]));
    app(RespondToShareProposal::class)->handle($share, $fitting, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'accept');
    expect($obligation->fresh()->status)->toBe(ObligationStatus::Settled);
});

test('expired proposals cannot be accepted and revoked shares cannot respond', function () {
    $owner = User::factory()->create();
    $record = wavesPromise($owner);
    $obligation = $record->obligations()->sole();
    $share = wavesVerifiedShare($owner, $record);

    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'pause',
        'expiresInDays' => 1,
    ]));
    $proposal->forceFill(['expires_at' => now()->subMinute()])->save();

    expect(fn () => app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'accept'))
        ->toThrow(ValidationException::class);
    expect($proposal->fresh()->status->value)->toBe(ProposalStatus::Expired->value);

    $second = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData(['kind' => 'pause']));
    app(RevokeRecordShare::class)->handle($owner, $share);
    expect(fn () => app(RespondToShareProposal::class)->handle($share->fresh(), $second, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'decline'))
        ->toThrow(ModelNotFoundException::class);
});

test('revised instalments proposal acceptance regenerates the schedule exactly once', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $record = wavesPromise($owner, visibility: 'shared');
    $profile = $record->profile;
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $obligation = $record->obligations()->sole();

    $proposal = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'revised_instalments',
        'count' => 4,
        'frequency' => 'monthly',
        'firstDueOn' => today()->addDays(15)->toDateString(),
    ]));
    $share = wavesVerifiedShare($owner, $record);
    app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'Amina Binti Ali']), 'accept');

    $instalments = $obligation->instalments()->orderBy('sequence')->get();
    expect($instalments)->toHaveCount(4)
        ->and($instalments->sum('amount_minor'))->toBe(10000);
});

test('guest reported payment stays proposed and reported until the owner confirms it mutually', function () {
    $owner = User::factory()->create();
    $record = wavesPromise($owner);
    $obligation = $record->obligations()->sole();
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]))['share'];
    $snapshot = app(AgreementSnapshot::class)->forRecord($record);
    $hash = app(AgreementSnapshot::class)->obligationDisputeHash($record, (string) $obligation->getKey(), $snapshot);

    $movement = app(ReportSharePayment::class)->handle($share, ReportSharePaymentData::fromInput([
        'name' => 'Amina Binti Ali',
        'obligationId' => $obligation->getKey(),
        'amount' => '25.00',
        'occurredOn' => today()->toDateString(),
        'reference' => 'BANK-REF-1',
        'financialHash' => $hash,
    ]));

    expect($movement->status)->toBe(MovementStatus::Proposed)
        ->and($movement->verification_level)->toBe(VerificationLevel::Reported)
        ->and($obligation->moneyMovements()->where('status', MovementStatus::Confirmed->value)->count())->toBe(1);

    expect(fn () => app(ReportSharePayment::class)->handle($share, ReportSharePaymentData::fromInput([
        'name' => 'Amina Binti Ali',
        'obligationId' => $obligation->getKey(),
        'amount' => '25.00',
        'occurredOn' => today()->toDateString(),
        'reference' => 'BANK-REF-1',
        'financialHash' => $hash,
    ])))->toThrow(ValidationException::class);

    $confirmed = app(ConfirmProposedMovement::class)->handle($owner, $movement);
    expect($confirmed->status)->toBe(MovementStatus::Confirmed)
        ->and($confirmed->verification_level)->toBe(VerificationLevel::MutuallyConfirmed)
        ->and($confirmed->verification_level)->not->toBe(VerificationLevel::ExternalVerified);
});

test('manual capture keeps unknowns out of the ledger until assigned and confirmed', function () {
    $owner = User::factory()->create();
    $record = wavesPromise($owner);
    $obligation = $record->obligations()->sole();
    $profile = $record->profile;
    $movementsBefore = $obligation->moneyMovements()->count();

    $row = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput([
        'partyName' => 'Amina Binti Ali',
        'description' => 'Paid part of the travel costs',
    ]));
    expect($row->status)->toBe(ImportRowStatus::Pending)
        ->and($row->unknown_fields)->toContain('amount', 'date', 'direction', 'currency')
        ->and($row->amount_minor)->toBeNull()
        ->and($obligation->moneyMovements()->count())->toBe($movementsBefore);

    $again = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput([
        'partyName' => 'Amina Binti Ali',
        'description' => 'Paid part of the travel costs',
    ]));
    expect($again->getKey())->not->toBe($row->getKey())
        ->and($again->status)->toBe(ImportRowStatus::Pending);

    expect(fn () => app(ConfirmImportRow::class)->handle($owner, $row))->toThrow(ValidationException::class);

    $assigned = app(AssignImportRow::class)->handle($owner, $row, AssignImportRowData::fromInput([
        'obligationId' => $obligation->getKey(),
        'amount' => '30.00',
        'currency' => 'MYR',
        'occurredOn' => today()->toDateString(),
        'direction' => 'payable',
    ]));
    expect($assigned->unknown_fields)->not->toContain('amount', 'date', 'obligation');

    $movement = app(ConfirmImportRow::class)->handle($owner, $assigned);
    expect($movement->status)->toBe(MovementStatus::Confirmed)
        ->and($movement->verification_level)->toBe(VerificationLevel::Reported)
        ->and($assigned->fresh()->status)->toBe(ImportRowStatus::Matched);
});

test('matcher flags a possible duplicate capture against an existing movement', function () {
    $owner = User::factory()->create();
    $record = wavesPromise($owner);
    $obligation = $record->obligations()->sole();
    $profile = $record->profile;

    $opening = $obligation->moneyMovements()->where('entry', 'opening_balance')->firstOrFail();
    $row = app(CreateCaptureItem::class)->handle($owner, $profile, CaptureItemData::fromInput([
        'partyName' => 'Amina Binti Ali',
        'amount' => '100.00',
        'currency' => 'MYR',
        'occurredOn' => $opening->occurred_on->toDateString(),
        'direction' => 'payable',
        'description' => $obligation->title,
        'externalReference' => 'DUP-1',
    ]));

    expect($row->suggested_obligation_id)->toBe($obligation->getKey())
        ->and($row->unknown_fields)->toContain('possible_duplicate')
        ->and($row->confidence_bps)->toBeLessThanOrEqual(4000);
});

test('party PDF statement exports confirmed history without proposed movements', function () {
    $owner = User::factory()->create();
    $record = wavesPromise($owner);
    $obligation = $record->obligations()->sole();
    $party = $record->counterparties()->firstOrFail();
    $profile = $record->profile;
    $obligation->moneyMovements()->create([
        'entry' => 'fee',
        'amount_minor' => 777,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Proposed,
        'note' => 'PROPOSEDSECRET',
        'verification_level' => VerificationLevel::Unverified,
        'recorded_by' => $owner->getKey(),
    ]);

    $response = $this->actingAs($owner)->get(route('people.statement.pdf', ['profile' => $profile, 'party' => $party]));
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $content = (string) $response->getContent();
    expect($content)->toStartWith('%PDF')
        ->and($content)->toContain('Amina Binti Ali')
        ->and($content)->not->toContain('PROPOSEDSECRET');
});

test('only evidence marked shared is downloadable by the guest recipient and filenames stay private', function () {
    $owner = User::factory()->create();
    $record = wavesPromise($owner);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
    $profile = $record->profile;

    $shared = Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $record->getMorphClass(),
        'attachable_id' => $record->getKey(),
        'recorded_by' => $owner->getKey(),
        'original_name' => 'secret-recipient-name.pdf',
        'category' => 'receipt',
        'is_shared' => true,
        'link_url' => 'https://example.test/receipt',
        'disk_path' => null,
    ]);
    $private = Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $record->getMorphClass(),
        'attachable_id' => $record->getKey(),
        'recorded_by' => $owner->getKey(),
        'original_name' => 'private.pdf',
        'category' => 'receipt',
        'is_shared' => false,
        'link_url' => 'https://example.test/private',
        'disk_path' => null,
    ]);

    $this->get(route('shares.show', ['token' => $share['token']]))
        ->assertOk()
        ->assertDontSee('secret-recipient-name.pdf')
        ->assertDontSee('private.pdf');

    $this->get(route('shares.evidence.download', ['token' => $share['token'], 'attachment' => $shared->getKey()]))
        ->assertRedirect('https://example.test/receipt');
    $this->get(route('shares.evidence.download', ['token' => $share['token'], 'attachment' => $private->getKey()]))
        ->assertNotFound();
});

test('guest payment report replays under its submission key without duplicating the proposed movement', function () {
    $owner = User::factory()->create();
    $record = wavesPromise($owner);
    $obligation = $record->obligations()->sole();
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]))['share'];
    $snapshot = app(AgreementSnapshot::class)->forRecord($record);
    $hash = app(AgreementSnapshot::class)->obligationDisputeHash($record, (string) $obligation->getKey(), $snapshot);
    $payload = [
        'name' => 'Amina Binti Ali',
        'obligationId' => $obligation->getKey(),
        'amount' => '25.00',
        'occurredOn' => today()->toDateString(),
        'reference' => 'BANK-REF-REPLAY',
        'financialHash' => $hash,
    ];

    $first = app(ReportSharePayment::class)->handle($share, ReportSharePaymentData::fromInput($payload), 'guest-payment-key');
    $replay = app(ReportSharePayment::class)->handle($share, ReportSharePaymentData::fromInput($payload), 'guest-payment-key');

    expect($replay->getKey())->toBe($first->getKey())
        ->and($obligation->moneyMovements()->where('status', MovementStatus::Proposed->value)->count())->toBe(1);

    expect(fn () => app(ReportSharePayment::class)->handle($share, ReportSharePaymentData::fromInput([
        ...$payload,
        'amount' => '26.00',
    ]), 'guest-payment-key'))->toThrow(ValidationException::class)
        ->and($obligation->moneyMovements()->where('status', MovementStatus::Proposed->value)->count())->toBe(1);
});

test('profile proposal creation replays under its submission key and rejects changed terms', function () {
    $owner = User::factory()->create();
    $record = wavesPromise($owner);
    $obligation = $record->obligations()->sole();

    $first = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'due_date_extension',
        'dueOn' => today()->addDays(30)->toDateString(),
    ]), 'proposal-create-key');
    $replay = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'due_date_extension',
        'dueOn' => today()->addDays(30)->toDateString(),
    ]), 'proposal-create-key');

    expect($replay->getKey())->toBe($first->getKey())
        ->and($record->proposals()->count())->toBe(1);

    expect(fn () => app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'due_date_extension',
        'dueOn' => today()->addDays(31)->toDateString(),
    ]), 'proposal-create-key'))->toThrow(ValidationException::class)
        ->and($record->proposals()->count())->toBe(1);

    $second = app(CreateRecordProposal::class)->handle($owner, $obligation, wavesProposalData([
        'kind' => 'due_date_extension',
        'dueOn' => today()->addDays(30)->toDateString(),
    ]), 'proposal-create-key-2');

    expect($second->getKey())->not->toBe($first->getKey())
        ->and($record->proposals()->count())->toBe(2);
});
