<?php

use App\Features\PromiseTracker\Actions\Data\AddBudgetIncomeData;
use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Actions\Data\ShareProposalResponseData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Obligations\GenerateOccurrences;
use App\Features\PromiseTracker\Actions\Obligations\SetObligationShares;
use App\Features\PromiseTracker\Actions\Plans\AddBudgetIncome;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Actions\Proposals\CreateRecordProposal;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\RequestShareVerification;
use App\Features\PromiseTracker\Actions\Shares\RespondToShareProposal;
use App\Features\PromiseTracker\Actions\Shares\VerifyShareVerification;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Domain\Queries\CashFlowForecast;
use App\Features\PromiseTracker\Domain\Queries\DueDateQuery;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\PartyExposure;
use App\Features\PromiseTracker\Domain\Queries\PreLendingAssessment;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ShareVerificationCode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

pest()->use(RefreshDatabase::class);

function accVerifiedShare(User $owner, Record $record, string $partyName, string $email): RecordShare
{
    $party = $record->counterparties()->where('display_name', $partyName)->firstOrFail();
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

function accParty(FinancialProfile $profile, string $name): Party
{
    return $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => $name,
        'status' => PartyStatus::Active,
    ]);
}

test('waves 05-07 acceptance: shortfall, negotiation, protected pre-lending, household splits and recurrence reconcile', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = User::factory()->create();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $today = CarbonImmutable::today($profile->timezone);

    // Salary arrives after the rent due date; an uncertain receivable exists.
    $rentRecord = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Acceptance landlord',
        'direction' => Direction::Payable->value,
        'amount' => '1000.00',
        'dueOn' => $today->addDays(5)->toDateString(),
        'visibility' => 'shared',
    ], 'MYR'));
    $rent = $rentRecord->obligations->sole();
    app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Uncertain debtor',
        'direction' => Direction::Receivable->value,
        'amount' => '500.00',
        'dueOn' => $today->addDays(3)->toDateString(),
        'visibility' => 'shared',
    ], 'MYR'));
    app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'AcceptanceSecret',
        'direction' => Direction::Payable->value,
        'amount' => '50.00',
        'dueOn' => $today->addDays(2)->toDateString(),
        'visibility' => 'private',
    ], 'MYR'));

    $period = app(CreateBudgetPeriod::class)->handle($owner, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => $today->toDateString(),
        'endsOn' => $today->addDays(30)->toDateString(),
        'income' => '0',
        'essentials' => '500.00',
        'reserve' => '100.00',
        'currency' => 'MYR',
    ]));
    app(AddBudgetIncome::class)->handle($owner, $period, AddBudgetIncomeData::fromInput([
        'occurredOn' => $today->addDays(10)->toDateString(),
        'amount' => '3000.00',
        'label' => 'Salary',
    ], 'MYR'));

    $forecast = app(CashFlowForecast::class);
    $default = $forecast->forPeriod($owner, $period);
    $withReceipts = $forecast->forPeriod($owner, $period, CashFlowOptions::fromInput(['includeExpectedReceipts' => true]));
    $funded = $forecast->forPeriod($owner, $period, CashFlowOptions::fromInput([
        'startingCashMinor' => 120000,
        'includeExpectedReceipts' => true,
    ]));

    expect($default['feasible'])->toBeFalse()
        ->and($default['expected_receivables_minor'])->toBe(50000)
        ->and($default['included_receipts_minor'])->toBe(0)
        ->and($withReceipts['feasible'])->toBeFalse()
        ->and($withReceipts['included_receipts_minor'])->toBe(50000)
        ->and($funded['feasible'])->toBeTrue();

    // Pre-lending preserves protected funds and assumes no repayment.
    $preLending = app(PreLendingAssessment::class)->assess($owner, $period, 200000, 100000, 30);
    expect($preLending['protected_minor'])->toBe(60000)
        ->and($preLending['remaining_buffer_minor'])->toBe(200000 - 60000 - 100000);

    // A private pause choice becomes a proposal; nothing changes until accepted.
    $proposal = app(CreateRecordProposal::class)->handle($owner, $rent, CreateRecordProposalData::fromInput([
        'kind' => ProposalKind::Pause->value,
        'send' => true,
        'rationale' => 'Salary falls after the due date this month.',
    ]));
    expect($proposal->status)->toBe(ProposalStatus::Sent)
        ->and($rent->fresh()->status)->toBe(ObligationStatus::Open);

    $rentShare = accVerifiedShare($owner, $rentRecord, 'Acceptance landlord', 'landlord@example.test');
    app(RespondToShareProposal::class)->handle($rentShare, $proposal, ShareProposalResponseData::fromInput(['name' => 'Acceptance landlord']), 'accept');
    expect($rent->fresh()->status)->toBe(ObligationStatus::Paused);

    // Household fixed shares stay independent: Bala's attributed payment
    // settles only Bala's share; Amir and Cara remain exactly as agreed.
    $amir = accParty($profile, 'AccAmir');
    $bala = accParty($profile, 'AccBala');
    $cara = accParty($profile, 'AccCara');
    $expenseRecord = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyId' => $amir->getKey(),
        'partyName' => 'AccAmir',
        'direction' => Direction::Payable->value,
        'amount' => '90.00',
        'visibility' => 'shared',
        'template' => 'shared_expenses',
    ], 'MYR'));
    $expense = $expenseRecord->obligations->sole();
    app(SetObligationShares::class)->handle($owner, $expense, SetObligationSharesData::fromInput([
        'shares' => [
            ['partyId' => (string) $amir->getKey(), 'fixedAmount' => '30.00'],
            ['partyId' => (string) $bala->getKey(), 'fixedAmount' => '40.00'],
            ['partyId' => (string) $cara->getKey(), 'fixedAmount' => '20.00'],
        ],
    ]));

    app(RecordMoneyMovement::class)->handle($owner, $expense, RecordMovementData::settlement(4000, 'MYR', $today->toDateString())->withAttributedParty((string) $bala->getKey()));

    $exposure = app(PartyExposure::class);
    expect(app(OutstandingBalance::class)->forObligation($expense->fresh()))->toBe(['MYR' => 5000])
        ->and($exposure->forParty($bala, $owner)['to_pay'])->toBe([])
        ->and($exposure->forParty($amir, $owner)['to_pay'])->toBe(['MYR' => 3000])
        ->and($exposure->forParty($cara, $owner)['to_pay'])->toBe(['MYR' => 2000]);

    // The member calendar never discloses the owner's private record.
    $visibility = app(RecordVisibilityQuery::class);
    $memberTitles = array_column(app(DueDateQuery::class)->upcomingCalendar($visibility->forProfile($profile, $member), $profile, 14), 'title');
    expect($memberTitles)->not->toContain('AcceptanceSecret');

    // Recurring rent generates each occurrence exactly once.
    $parentRecord = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'template' => 'rent',
        'partyName' => 'Recurring landlord',
        'direction' => Direction::Payable->value,
        'amount' => '1200.00',
        'recurrenceAmount' => '1200.00',
        'recurrenceStartOn' => $today->toDateString(),
        'recurrenceEndOn' => $today->addMonthsNoOverflow(2)->toDateString(),
        'visibility' => 'shared',
    ], 'MYR'));
    $parent = $parentRecord->obligations->sole();

    $generated = app(GenerateOccurrences::class)->handle($owner, $parent);
    expect($generated)->toHaveCount(3)
        ->and(app(GenerateOccurrences::class)->handle($owner, $parent))->toBe([])
        ->and($parent->occurrences()->count())->toBe(3);
});
