<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Data\ImportProfileExportData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\RecordSettlementConsentData;
use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Actions\Imports\ImportProfileExport;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Obligations\GenerateOccurrences;
use App\Features\PromiseTracker\Actions\Obligations\SetObligationShares;
use App\Features\PromiseTracker\Actions\Proposals\CreateRecordProposal;
use App\Features\PromiseTracker\Actions\Proposals\RecordSettlementConsent;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ShareMode;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

pest()->use(RefreshDatabase::class);

function erParty(FinancialProfile $profile, string $name): Party
{
    return $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => $name,
        'status' => PartyStatus::Active,
    ]);
}

test('export restore round-trips kinds, recurrence, fixed shares, attributed payments and settlement consents', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $today = today($profile->timezone);
    $amir = erParty($profile, 'ErAmir');
    $bala = erParty($profile, 'ErBala');
    $cara = erParty($profile, 'ErCara');

    $conditionalRecord = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'ErGuarantor',
        'direction' => Direction::Payable->value,
        'amount' => '700.00',
        'dueOn' => $today->addDays(9)->toDateString(),
        'visibility' => 'shared',
        'kind' => ObligationKind::Conditional->value,
        'activationNote' => 'Activates on borrower default.',
    ], 'MYR'));

    $expenseRecord = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyId' => $amir->getKey(),
        'partyName' => 'ErAmir',
        'direction' => Direction::Payable->value,
        'amount' => '90.00',
        'visibility' => 'shared',
        'template' => 'shared_expenses',
    ], 'MYR'));
    $expense = $expenseRecord->obligations->sole();
    app(SetObligationShares::class)->handle($user, $expense, SetObligationSharesData::fromInput([
        'shares' => [
            ['partyId' => (string) $amir->getKey(), 'fixedAmount' => '30.00'],
            ['partyId' => (string) $bala->getKey(), 'fixedAmount' => '40.00'],
            ['partyId' => (string) $cara->getKey(), 'fixedAmount' => '20.00'],
        ],
    ]));
    app(RecordMoneyMovement::class)->handle($user, $expense, RecordMovementData::settlement(4000, 'MYR', $today->toDateString())->withAttributedParty((string) $bala->getKey()));

    $parentRecord = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'template' => 'rent',
        'partyName' => 'ErLandlord',
        'direction' => Direction::Payable->value,
        'amount' => '1200.00',
        'recurrenceAmount' => '1200.00',
        'recurrenceStartOn' => $today->toDateString(),
        'recurrenceEndOn' => $today->addMonthsNoOverflow(1)->toDateString(),
        'visibility' => 'shared',
    ], 'MYR'));
    $parent = $parentRecord->obligations->sole();
    app(GenerateOccurrences::class)->handle($user, $parent);

    $fromRecord = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'ErAhmad',
        'direction' => Direction::Receivable->value,
        'amount' => '500.00',
        'visibility' => 'shared',
    ], 'MYR'));
    $toRecord = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'ErBalaPayable',
        'direction' => Direction::Payable->value,
        'amount' => '500.00',
        'visibility' => 'shared',
    ], 'MYR'));
    $proposal = app(CreateRecordProposal::class)->handle($user, $toRecord->obligations->sole(), CreateRecordProposalData::fromInput([
        'kind' => ProposalKind::TriPartySettlement->value,
        'fromObligationId' => (string) $fromRecord->obligations->sole()->getKey(),
        'toObligationId' => (string) $toRecord->obligations->sole()->getKey(),
        'amount' => '500.00',
        'currency' => 'MYR',
        'send' => true,
    ]));
    $fromParty = $fromRecord->counterparties()->firstOrFail();
    app(RecordSettlementConsent::class)->handle($user, $proposal, RecordSettlementConsentData::fromInput([
        'partyId' => (string) $fromParty->getKey(),
        'note' => 'ErAhmad confirmed by phone.',
    ]));

    $response = $this->actingAs($user)->get(route('profile.exports.zip', $profile));
    $response->assertOk();
    expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class);
    $archivePath = $response->baseResponse->getFile()->getPathname();
    $archiveBytes = file_get_contents($archivePath);
    @unlink($archivePath);
    expect(is_string($archiveBytes) && $archiveBytes !== '')->toBeTrue();

    $restored = app(ImportProfileExport::class)->handle($user, ImportProfileExportData::fromInput([
        'file' => UploadedFile::fake()->createWithContent('ipromise-profile.zip', $archiveBytes),
    ]));

    $restoredConditional = $restored->records()->where('title', $conditionalRecord->title)->firstOrFail()->obligations()->sole();
    expect($restoredConditional->kind)->toBe(ObligationKind::Conditional)
        ->and($restoredConditional->activation_note)->toBe('Activates on borrower default.')
        ->and($restoredConditional->isActive())->toBeFalse();

    $restoredShares = $restored->records()->where('title', $expenseRecord->title)->firstOrFail()->obligations()->sole()
        ->shares()->with('party')->get()
        ->map(static fn ($share): array => ['party' => $share->party->display_name, 'mode' => $share->mode, 'fixed_minor' => (int) $share->fixed_minor])
        ->sortBy('party')->values()->all();
    expect($restoredShares)->toBe([
        ['party' => 'ErAmir', 'mode' => ShareMode::Fixed, 'fixed_minor' => 3000],
        ['party' => 'ErBala', 'mode' => ShareMode::Fixed, 'fixed_minor' => 4000],
        ['party' => 'ErCara', 'mode' => ShareMode::Fixed, 'fixed_minor' => 2000],
    ]);

    $restoredExpense = $restored->records()->where('title', $expenseRecord->title)->firstOrFail()->obligations()->sole();
    $restoredMovement = $restoredExpense->moneyMovements()->whereNotNull('party_id')->sole();
    expect($restoredMovement->party_id)->not->toBeNull()
        ->and($restoredMovement->attributedParty->display_name)->toBe('ErBala');

    $restoredParent = $restored->records()->where('title', $parentRecord->title)->firstOrFail()->obligations()->where('kind', ObligationKind::Recurring->value)->sole();
    expect($restoredParent->recurrence)->not->toBeNull()
        ->and($restoredParent->recurrence->occurrence_amount_minor)->toBe(120000)
        ->and($restoredParent->occurrences()->count())->toBe(2);

    $restoredProposal = $restored->records()->where('title', $toRecord->title)->firstOrFail()->proposals()->where('kind', ProposalKind::TriPartySettlement->value)->sole();
    expect($restoredProposal->consents()->count())->toBe(1)
        ->and($restoredProposal->consents()->sole()->party->display_name)->toBe('ErAhmad');
});
