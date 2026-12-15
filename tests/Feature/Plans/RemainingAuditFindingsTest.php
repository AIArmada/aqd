<?php

use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\AllocateCaptureRowData;
use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\ImportProfileExportData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Actions\Imports\AllocateCaptureRow;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureItem;
use App\Features\PromiseTracker\Actions\Imports\ImportProfileExport;
use App\Features\PromiseTracker\Actions\Money\ConfirmProposedMovement;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Obligations\AddObligation;
use App\Features\PromiseTracker\Actions\Obligations\SetObligationShares;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Domain\Queries\CashFlowForecast;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\PaymentReconciliation;
use App\Features\PromiseTracker\Domain\Queries\ProfileExport;
use App\Features\PromiseTracker\Domain\Queries\RemainingShareAmounts;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationShare;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ZipArchive;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: Obligation} */
function raPromise(User $user, string $party, string $amount): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $party,
        'direction' => Direction::Payable->value,
        'amount' => $amount,
    ], 'MYR'));

    return [$record, $record->obligations->firstOrFail()];
}

function raToday(User $user): CarbonImmutable
{
    return CarbonImmutable::today($user->financialProfiles()->firstOrFail()->timezone);
}

test('the same bank transaction cannot post twice across promises but distinct transfers keep their reference', function () {
    $user = User::factory()->create();
    [, $first] = raPromise($user, 'First lender', '100.00');
    [, $second] = raPromise($user, 'Second lender', '100.00');
    [, $otherTenant] = raPromise(User::factory()->create(), 'Other tenant lender', '100.00');
    $today = raToday($user);
    $writer = app(RecordMoneyMovement::class);
    $payAs = (static fn (User $actor, Obligation $obligation, int $amount, string $reference, CarbonImmutable $date): MoneyMovement => $writer->handle($actor, $obligation, RecordMovementData::confirmed($amount, 'MYR', MoneyEntry::Payment, $date->toDateString(), null, null, 'money_movement_recorded', $reference)));

    $payAs($user, $first, 5000, 'BANK-REF-1', $today);

    expect(fn () => $payAs($user, $second, 5000, 'BANK-REF-1', $today))->toThrow(ValidationException::class)
        ->and(fn () => $payAs($user, $first, 5000, 'BANK-REF-1', $today))->toThrow(ValidationException::class);

    // Same reference, different value date or amount: legitimate distinct transfers.
    $payAs($user, $second, 5000, 'BANK-REF-1', $today->subDay());
    $payAs($user, $second, 2500, 'BANK-REF-1', $today);

    // Another tenant may use the same reference for its own transaction.
    $otherOwner = $otherTenant->record->profile->owner;
    $payAs($otherOwner, $otherTenant, 5000, 'BANK-REF-1', $today);

    expect(app(OutstandingBalance::class)->forObligation($first->fresh()))->toBe(['MYR' => 5000])
        ->and(app(OutstandingBalance::class)->forObligation($second->fresh()))->toBe(['MYR' => 2500]);
});

test('confirmation rechecks bank-reference identity against confirmed movements', function () {
    $user = User::factory()->create();
    [, $first] = raPromise($user, 'First lender', '100.00');
    [, $second] = raPromise($user, 'Second lender', '100.00');
    $today = raToday($user);

    $proposed = MoneyMovement::factory()->proposed()->create([
        'obligation_id' => $second->getKey(),
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 5000,
        'currency' => 'MYR',
        'occurred_on' => $today->toDateString(),
        'source_reference' => 'BANK-REF-9',
        'recorded_by' => $user->getKey(),
    ]);
    app(RecordMoneyMovement::class)->handle($user, $first, RecordMovementData::confirmed(
        5000, 'MYR', MoneyEntry::Payment, $today->toDateString(), null, null, 'money_movement_recorded', 'BANK-REF-9',
    ));

    expect(fn () => app(ConfirmProposedMovement::class)->handle($user, $proposed))->toThrow(ValidationException::class)
        ->and($proposed->fresh()->status)->toBe(MovementStatus::Proposed);
});

test('equal split legs of one capture are one transaction not duplicates', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    [$record, $first] = raPromise($user, 'Split lender', '100.00');
    $second = app(AddObligation::class)->handle($user, $record, AddObligationData::fromInput([
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));

    $row = app(CreateCaptureItem::class)->handle($user, $profile, CaptureItemData::fromInput([
        'partyName' => 'Split lender',
        'amount' => '100.00',
        'currency' => 'MYR',
        'occurredOn' => raToday($user)->toDateString(),
        'direction' => 'payable',
        'description' => 'Split payment',
        'externalReference' => 'SPLIT-EQUAL-1',
    ]));

    $movements = app(AllocateCaptureRow::class)->handle($user, $row, AllocateCaptureRowData::fromInput([
        'allocations' => [
            ['obligationId' => $first->getKey(), 'amount' => '50.00'],
            ['obligationId' => $second->getKey(), 'amount' => '50.00'],
        ],
    ]));

    expect($movements)->toHaveCount(2);

    $reconciliation = app(PaymentReconciliation::class)->forProfile($profile, $user);
    expect($reconciliation['duplicate_references'])->toBe([]);
});

test('reconciliation groups identical bank transactions and ignores distinct dates', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    [, $first] = raPromise($user, 'Recon lender', '100.00');
    [, $second] = raPromise($user, 'Recon lender two', '100.00');
    $today = raToday($user);

    foreach ([$first, $second] as $obligation) {
        MoneyMovement::factory()->create([
            'obligation_id' => $obligation->getKey(),
            'entry' => MoneyEntry::Payment,
            'amount_minor' => 7000,
            'currency' => 'MYR',
            'occurred_on' => $today->toDateString(),
            'source_reference' => 'RECON-DUP-1',
            'status' => MovementStatus::Confirmed,
            'recorded_by' => $user->getKey(),
        ]);
    }
    MoneyMovement::factory()->create([
        'obligation_id' => $first->getKey(),
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 7000,
        'currency' => 'MYR',
        'occurred_on' => $today->subDay()->toDateString(),
        'source_reference' => 'RECON-DUP-1',
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);

    $reconciliation = app(PaymentReconciliation::class)->forProfile($profile, $user);
    $duplicates = collect($reconciliation['duplicate_references']);

    expect($duplicates)->toHaveCount(1)
        ->and($duplicates->first()['source_reference'])->toBe('RECON-DUP-1')
        ->and($duplicates->first()['count'])->toBe(2)
        ->and($duplicates->first()['amount_minor'])->toBe(7000)
        ->and($duplicates->first()['occurred_on'])->toBe($today->toDateString());
});

test('share baselines are always stored and cannot be omitted', function () {
    $user = User::factory()->create();
    [, $obligation] = raPromise($user, 'Baseline lender', '10.00');
    $party = $obligation->record->counterparties()->firstOrFail();

    expect(fn () => DB::transaction(static fn () => $obligation->shares()->create([
        'party_id' => $party->getKey(),
        'share_bps' => 10000,
    ])))->toThrow(QueryException::class);

    $share = ObligationShare::factory()->for($obligation)->create([
        'party_id' => $party->getKey(),
        'share_bps' => 10000,
        'baseline_minor' => 1000,
    ]);

    expect($share->baseline_minor)->toBe(1000)
        ->and(app(RemainingShareAmounts::class)->forObligations(new Collection([$obligation->fresh()])))->toBe([
            (string) $obligation->getKey() => [(string) $party->getKey() => 1000],
        ]);
});

test('restore rejects shares without a baseline allocation', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    [$record, $obligation] = raPromise($user, 'Restore baseline lender', '20.00');
    $party = $record->counterparties()->firstOrFail();
    app(SetObligationShares::class)->handle($user, $obligation, SetObligationSharesData::fromInput([
        'shares' => [['partyId' => (string) $party->getKey(), 'shareBps' => 10000]],
    ]));

    $payload = app(ProfileExport::class)->payload($profile, $user);
    unset($payload['records'][0]['obligations'][0]['obligation_shares'][0]['baseline_minor']);

    $zipPath = tempnam(sys_get_temp_dir(), 'baseline-profile-export-');
    expect($zipPath)->toBeString();
    $zip = new ZipArchive;
    expect($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $zip->addFromString('export.json', json_encode($payload, JSON_THROW_ON_ERROR));
    $zip->close();

    try {
        expect(fn () => app(ImportProfileExport::class)->handle($user, ImportProfileExportData::fromInput([
            'file' => new UploadedFile($zipPath, 'baseline-profile.zip', 'application/zip', UPLOAD_ERR_OK, true),
        ])))->toThrow(ValidationException::class);
    } finally {
        @unlink($zipPath);
    }

    expect($user->financialProfiles()->count())->toBe(1);
});

test('undated forecast carries one consistent assumption flag', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    raPromise($user, 'Undated lender', '400.00');
    $today = raToday($user);
    $period = app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => $today->toDateString(),
        'endsOn' => $today->addDays(30)->toDateString(),
        'income' => '0',
        'essentials' => '0',
        'reserve' => '0',
        'currency' => 'MYR',
    ]));

    $uncovered = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 10000]));
    $covered = app(CashFlowForecast::class)->forPeriod($user, $period, CashFlowOptions::fromInput(['startingCashMinor' => 50000]));

    expect($uncovered['assumptions'])->toContain('plans.assumption_undated_not_dated')
        ->and($uncovered['assumptions'])->not->toContain('plans.assumption_undated_excluded')
        ->and($uncovered['assumptions'])->not->toContain('plans.assumption_undated_in_feasibility')
        ->and($covered['assumptions'])->toContain('plans.assumption_undated_not_dated')
        ->and($covered['feasible'])->toBeTrue();
});
