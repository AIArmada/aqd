<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\RecordSettlementConsentData;
use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Actions\Data\ShareProposalResponseData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Obligations\SetObligationShares;
use App\Features\PromiseTracker\Actions\Proposals\CreateRecordProposal;
use App\Features\PromiseTracker\Actions\Proposals\RecordSettlementConsent;
use App\Features\PromiseTracker\Actions\Proposals\RespondToRecordProposal;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\RequestShareVerification;
use App\Features\PromiseTracker\Actions\Shares\RespondToShareProposal;
use App\Features\PromiseTracker\Actions\Shares\VerifyShareVerification;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Domain\Enums\ShareVerificationLevel;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ShareVerificationCode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: Obligation} */
function stPromise(User $owner, string $partyName, string $direction, string $amount): array
{
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => $partyName,
        'direction' => $direction,
        'amount' => $amount,
        'dueOn' => today()->addDays(10)->toDateString(),
        'visibility' => 'shared',
    ], 'MYR'));

    return [$record, $record->obligations()->sole()];
}

function stSettlement(User $owner, Obligation $from, Obligation $to, string $amount = '500.00'): RecordProposal
{
    return app(CreateRecordProposal::class)->handle($owner, $to, CreateRecordProposalData::fromInput([
        'kind' => 'tri_party_settlement',
        'fromObligationId' => (string) $from->getKey(),
        'toObligationId' => (string) $to->getKey(),
        'amount' => $amount,
        'currency' => 'MYR',
        'send' => true,
        'expiresInDays' => 14,
    ]));
}

function stVerifiedShare(User $owner, Record $record, string $email): RecordShare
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

function stBalance(Obligation $obligation): int
{
    return app(OutstandingBalance::class)->forObligation($obligation)['MYR'] ?? 0;
}

test('settlement applies atomically once every named party consents', function () {
    $owner = User::factory()->create();
    [$fromRecord, $from] = stPromise($owner, 'Ahmad', Direction::Receivable->value, '500.00');
    [$toRecord, $to] = stPromise($owner, 'Bala', Direction::Payable->value, '500.00');
    $proposal = stSettlement($owner, $from, $to);

    expect($proposal->status)->toBe(ProposalStatus::Sent);

    $fromParty = $fromRecord->counterparties()->firstOrFail();
    app(RecordSettlementConsent::class)->handle($owner, $proposal, RecordSettlementConsentData::fromInput([
        'partyId' => (string) $fromParty->getKey(),
        'note' => 'Ahmad confirmed by phone on '.today()->toDateString().'.',
    ]));

    // First consent alone moves nothing.
    expect($proposal->fresh()->status)->toBe(ProposalStatus::Sent)
        ->and(stBalance($from->fresh()))->toBe(50000)
        ->and(stBalance($to->fresh()))->toBe(50000);

    // The second party consents through a verified share: the settlement applies at once.
    $share = stVerifiedShare($owner, $toRecord, 'bala@example.test');
    app(RespondToShareProposal::class)->handle($share, $proposal->fresh(), ShareProposalResponseData::fromInput(['name' => 'Bala']), 'accept');

    expect($proposal->fresh()->status)->toBe(ProposalStatus::Accepted)
        ->and($proposal->fresh()->applied_at)->not->toBeNull()
        ->and(stBalance($from->fresh()))->toBe(0)
        ->and(stBalance($to->fresh()))->toBe(0);

    $collection = $from->moneyMovements()->where('entry', 'collection')->sole();
    $payment = $to->moneyMovements()->where('entry', 'payment')->sole();

    expect($collection->linked_movement_id)->toBe($payment->getKey())
        ->and($payment->linked_movement_id)->toBe($collection->getKey())
        ->and($collection->calculation['settlement_proposal_id'])->toBe((string) $proposal->getKey())
        ->and($payment->calculation['settlement_proposal_id'])->toBe((string) $proposal->getKey())
        ->and($proposal->fresh()->consents()->count())->toBe(2)
        ->and($proposal->fresh()->consents()->where('level', ShareVerificationLevel::Verified->value)->count())->toBe(1);
});

test('profile-side acceptance cannot bypass consent and any side can veto', function () {
    $owner = User::factory()->create();
    [, $from] = stPromise($owner, 'Ahmad', Direction::Receivable->value, '500.00');
    [, $to] = stPromise($owner, 'Bala', Direction::Payable->value, '500.00');
    $proposal = stSettlement($owner, $from, $to);
    $member = User::factory()->create();
    ProfileMember::query()->forceCreate([
        'profile_id' => $owner->financialProfiles()->firstOrFail()->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
    ]);

    expect(fn () => app(RespondToRecordProposal::class)->handle($member, $proposal, 'accept'))->toThrow(ValidationException::class)
        ->and(fn () => app(RespondToRecordProposal::class)->handle($member, $proposal, 'decline'))->toThrow(ValidationException::class);

    // The invited recipient can still veto through their verified share.
    $share = stVerifiedShare($owner, $to->record, 'bala@example.test');
    app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'Bala']), 'decline');

    expect($proposal->fresh()->status)->toBe(ProposalStatus::Declined)
        ->and(stBalance($from->fresh()))->toBe(50000)
        ->and(stBalance($to->fresh()))->toBe(50000);
});

test('only named parties can consent and consent cannot repeat', function () {
    $owner = User::factory()->create();
    [, $from] = stPromise($owner, 'Ahmad', Direction::Receivable->value, '500.00');
    [, $to] = stPromise($owner, 'Bala', Direction::Payable->value, '500.00');
    [, $stranger] = stPromise($owner, 'Chong', Direction::Payable->value, '10.00');
    $proposal = stSettlement($owner, $from, $to);
    $strangerParty = $stranger->record->counterparties()->firstOrFail();

    expect(fn () => app(RecordSettlementConsent::class)->handle($owner, $proposal, RecordSettlementConsentData::fromInput([
        'partyId' => (string) $strangerParty->getKey(),
        'note' => 'Trying to consent.',
    ])))->toThrow(ValidationException::class);

    $fromParty = $from->record->counterparties()->firstOrFail();
    app(RecordSettlementConsent::class)->handle($owner, $proposal, RecordSettlementConsentData::fromInput([
        'partyId' => (string) $fromParty->getKey(),
        'note' => 'Confirmed.',
    ]));

    expect(fn () => app(RecordSettlementConsent::class)->handle($owner, $proposal, RecordSettlementConsentData::fromInput([
        'partyId' => (string) $fromParty->getKey(),
        'note' => 'Confirmed again.',
    ])))->toThrow(ValidationException::class);
});

test('settlement fails closed when balances no longer cover it, with no partial application', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $today = CarbonImmutable::today($profile->timezone)->toDateString();
    [$fromRecord, $from] = stPromise($owner, 'Ahmad', Direction::Receivable->value, '500.00');
    [, $to] = stPromise($owner, 'Bala', Direction::Payable->value, '500.00');
    $proposal = stSettlement($owner, $from, $to);

    // A partial collection lands after the offer is sent.
    app(RecordMoneyMovement::class)->handle($owner, $from, RecordMovementData::confirmed(
        40000, 'MYR', MoneyEntry::Collection, $today
    ));
    expect(stBalance($from->fresh()))->toBe(10000);

    $fromParty = $fromRecord->counterparties()->firstOrFail();
    app(RecordSettlementConsent::class)->handle($owner, $proposal, RecordSettlementConsentData::fromInput([
        'partyId' => (string) $fromParty->getKey(),
        'note' => 'Confirmed.',
    ]));

    $toParty = $to->record->counterparties()->firstOrFail();

    expect(fn () => app(RecordSettlementConsent::class)->handle($owner, $proposal, RecordSettlementConsentData::fromInput([
        'partyId' => (string) $toParty->getKey(),
        'note' => 'Confirmed.',
    ])))->toThrow(ValidationException::class);

    // Nothing applied: the partial collection stands and the payable is untouched.
    expect($proposal->fresh()->status)->toBe(ProposalStatus::Sent)
        ->and(stBalance($from->fresh()))->toBe(10000)
        ->and(stBalance($to->fresh()))->toBe(50000)
        ->and($to->moneyMovements()->count())->toBe(1);
});

test('settlement creation rejects crossed legs, splits and wrong currencies', function () {
    $owner = User::factory()->create();
    [, $receivable] = stPromise($owner, 'Ahmad', Direction::Receivable->value, '500.00');
    [, $payable] = stPromise($owner, 'Bala', Direction::Payable->value, '500.00');
    [, $otherPayable] = stPromise($owner, 'Chong', Direction::Payable->value, '500.00');

    // Legs crossed: the from leg must be a receivable and the to leg a payable.
    expect(fn () => stSettlement($owner, $payable, $receivable))->toThrow(ValidationException::class);

    // Split legs are rejected.
    $party = $payable->record->counterparties()->firstOrFail();
    app(SetObligationShares::class)->handle($owner, $payable, SetObligationSharesData::fromInput([
        'shares' => [['partyId' => (string) $party->getKey(), 'shareBps' => 10000]],
    ]));

    expect(fn () => stSettlement($owner, $receivable, $payable))->toThrow(ValidationException::class);

    // Wrong currency is rejected.
    expect(fn () => app(CreateRecordProposal::class)->handle($owner, $otherPayable, CreateRecordProposalData::fromInput([
        'kind' => 'tri_party_settlement',
        'fromObligationId' => (string) $receivable->getKey(),
        'toObligationId' => (string) $otherPayable->getKey(),
        'amount' => '10.00',
        'currency' => 'USD',
    ])))->toThrow(ValidationException::class);
});
