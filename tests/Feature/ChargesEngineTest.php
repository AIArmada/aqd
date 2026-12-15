<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\SaveChargeTermsData;
use App\Features\PromiseTracker\Actions\Data\UpdatePromiseDetailsData;
use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Actions\Money\ConfirmProposedMovement;
use App\Features\PromiseTracker\Actions\Money\DismissProposedMovement;
use App\Features\PromiseTracker\Actions\Money\GenerateCharges;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Money\VoidMovement;
use App\Features\PromiseTracker\Actions\Obligations\SaveChargeTerms;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Records\UpdatePromiseDetails;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Queries\BalanceBreakdown;
use App\Features\PromiseTracker\Domain\Queries\ChargeSchedulePreview;
use App\Features\PromiseTracker\Domain\Queries\ChargeTermsHash;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Show as PromiseShow;
use App\Features\PromiseTracker\Models\ActivityEntry;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('A2 charge copy matches the prescribed English wording and Malay meanings', function () {
    expect([
        __('charges.guard.label', [], 'en'),
        __('charges.guard.disclaimer', [], 'en'),
        __('charges.fixed_total.label', [], 'en'),
        __('charges.fixed_total.total_payable', [], 'en'),
        __('charges.fixed_total.agreed_upfront', [], 'en'),
        __('charges.fixed_total.agreed_upfront_required', [], 'en'),
        __('charges.guard.interest_blocked', [], 'en'),
        __('charges.guard.percentage_penalty_blocked', [], 'en'),
        __('charges.guard.non_fixed_profit_blocked', [], 'en'),
    ])->toBe([
        'Avoid interest (riba) and percentage penalties',
        'Labels here are not Shariah certification.',
        'Fixed total, agreed upfront',
        'Total amount agreed',
        'This total was agreed upfront',
        'Confirm that this total was agreed upfront.',
        'Interest charges are unavailable while this setting is on.',
        'Percentage penalties are unavailable while this setting is on.',
        'Only a fixed total agreed upfront is available for profit charges while this setting is on.',
    ])->and(__('charges.guard.interest_blocked', [], 'ms'))->toBe('Caj faedah tidak tersedia apabila tetapan ini dihidupkan.')
        ->and(__('charges.guard.percentage_penalty_blocked', [], 'ms'))->toBe('Penalti peratusan tidak tersedia apabila tetapan ini dihidupkan.')
        ->and(__('charges.guard.non_fixed_profit_blocked', [], 'ms'))->toBe('Hanya jumlah tetap yang dipersetujui lebih awal tersedia untuk caj keuntungan apabila tetapan ini dihidupkan.');
});

test('balance breakdown allocates settlements in either configured order', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Allocation order',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $terms = ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'allocation_order' => 'charges_first',
    ]);
    $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::InterestCharge,
        'amount_minor' => 2000,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);
    $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::Payment,
        'amount_minor' => 5000,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Confirmed,
        'recorded_by' => $user->getKey(),
    ]);

    $query = app(BalanceBreakdown::class);
    $chargesFirst = $query->forCurrency($obligation->fresh(), 'MYR');
    $terms->forceFill(['allocation_order' => 'principal_first'])->save();
    $principalFirst = $query->forCurrency($obligation->fresh(), 'MYR');

    expect($chargesFirst)->toMatchArray([
        'principal_in' => 10000,
        'charges_in' => 2000,
        'settled_total' => 5000,
        'unpaid_charges' => 0,
        'unpaid_principal' => 7000,
    ])->and($principalFirst)->toMatchArray([
        'principal_in' => 10000,
        'charges_in' => 2000,
        'settled_total' => 5000,
        'unpaid_charges' => 2000,
        'unpaid_principal' => 5000,
    ]);
});

test('charge terms reject guarded modes and changed hashes clear acceptance and downgrade auto apply', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Guarded terms',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $base = [
        'currency' => 'MYR',
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'rate' => '0.015',
        'basis' => 'flat',
        'period' => 'monthly',
        'graceDays' => 0,
        'cap' => '',
        'totalPayable' => '',
        'penaltyKind' => 'none',
        'penaltyValue' => '',
        'allocationOrder' => 'charges_first',
        'isFormal' => false,
        'fixedTotalAgreedUpfront' => false,
    ];
    $save = fn (array $overrides = []) => app(SaveChargeTerms::class)->handle(
        $user,
        $obligation,
        SaveChargeTermsData::fromInput(array_replace($base, $overrides)),
    );

    expect(fn () => $save())->toThrow(ValidationException::class);
    expect(fn () => $save([
        'kind' => 'profit',
        'basis' => 'flat',
    ]))->toThrow(ValidationException::class);
    expect(fn () => $save([
        'kind' => 'profit',
        'basis' => 'fixed_total',
        'rate' => '',
        'totalPayable' => '12.00',
        'penaltyKind' => 'percent_of_overdue',
        'penaltyValue' => '250',
        'fixedTotalAgreedUpfront' => true,
    ]))->toThrow(ValidationException::class);
    expect(fn () => $save([
        'kind' => 'profit',
        'basis' => 'fixed_total',
        'rate' => '',
        'totalPayable' => '12.00',
    ]))->toThrow(ValidationException::class);

    $profile->forceFill(['interest_free_mode' => false])->save();
    $save([
        'mode' => 'auto_apply',
        'isFormal' => true,
    ]);
    $hash = app(ChargeTermsHash::class)->forObligation($obligation->fresh());
    $changed = $save([
        'mode' => 'auto_apply',
        'kind' => 'interest',
        'rate' => '0.020',
        'isFormal' => true,
    ]);

    expect($changed->mode)->toBe('auto_propose')
        ->and($changed->terms_hash)->not->toBe($hash);

    $formalMode = $save([
        'mode' => 'auto_apply',
        'kind' => 'interest',
        'rate' => '0.020',
        'isFormal' => true,
    ]);

    expect($formalMode->mode)->toBe('auto_apply')
        ->and($formalMode->is_formal)->toBeTrue();
});

test('generation rechecks the profile guard after terms were saved', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Guard changed after saving',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.01500000',
    ]);
    $profile->forceFill(['interest_free_mode' => true])->save();

    expect(fn () => app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::parse('2026-02-01')))
        ->toThrow(ValidationException::class);
    expect($obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->exists())->toBeFalse();
});

test('manual guarded interest is rejected and proposed movements use the dismissal path', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Guarded manual movement',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();

    expect(fn () => app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(
        100,
        'MYR',
        MoneyEntry::InterestCharge,
        today()->toDateString(),
    )))->toThrow(ValidationException::class);

    $proposal = $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::Fee,
        'amount_minor' => 100,
        'currency' => 'MYR',
        'occurred_on' => today(),
        'status' => MovementStatus::Proposed,
        'recorded_by' => $user->getKey(),
    ]);

    expect(fn () => app(VoidMovement::class)->handle($user, $proposal, VoidMovementData::fromInput(['reason' => 'Wrong path'])))
        ->toThrow(ValidationException::class);

    $dismissed = app(DismissProposedMovement::class)->handle($user, $proposal);

    expect($dismissed->status)->toBe(MovementStatus::Voided)
        ->and($dismissed->void_reason)->toBe('Dismissed proposal')
        ->and($obligation->moneyMovements()->where('status', MovementStatus::Proposed->value)->exists())->toBeFalse();
});

test('fixed-total charge form uses the exact A2 copy', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Fixed total copy',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));

    Livewire::actingAs($user)
        ->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->set('chargeKind', 'profit')
        ->set('chargeBasis', 'fixed_total')
        ->set('chargeTotalPayable', '12.00')
        ->assertSee('Fixed total, agreed upfront')
        ->assertSee('Total amount agreed')
        ->assertSee('This total was agreed upfront')
        ->call('saveChargeTerms')
        ->assertHasErrors('fixedTotalAgreedUpfront')
        ->assertSee('Confirm that this total was agreed upfront.');
});

test('an auto propose charge does not change balance until confirmed', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Proposed charge',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $openingDate = CarbonImmutable::parse('2026-01-01');
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update([
        'occurred_on' => $openingDate->toDateString(),
    ]);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
    ]);

    $before = app(OutstandingBalance::class)->forObligation($obligation)['MYR'];
    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::parse('2026-02-01'));
    $proposed = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->firstOrFail();
    $afterProposal = app(OutstandingBalance::class)->forObligation($obligation->fresh())['MYR'];

    expect($proposed->status)->toBe(MovementStatus::Proposed)
        ->and($before)->toBe($afterProposal);

    app(ConfirmProposedMovement::class)->handle($user, $proposed);
    $afterConfirmation = app(OutstandingBalance::class)->forObligation($obligation->fresh())['MYR'];

    expect($proposed->fresh()->status)->toBe(MovementStatus::Confirmed)
        ->and($afterConfirmation)->toBe($before + 100);
});

test('auto apply requires current authenticated external-term attestation', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $createPromise = fn (string $name): Record => app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $name,
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $formal = $createPromise('Formal auto apply')->obligations->firstOrFail();
    $unaccepted = $createPromise('Unaccepted auto apply')->obligations->firstOrFail();
    foreach ([$formal, $unaccepted] as $obligation) {
        $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    }
    $formalTerms = ObligationChargeTerm::factory()->create([
        'obligation_id' => $formal->getKey(),
        'mode' => 'auto_apply',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
        'is_formal' => true,
    ]);
    $formalTerms->forceFill(['terms_hash' => app(ChargeTermsHash::class)->forObligation($formal->fresh())])->save();
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $unaccepted->getKey(),
        'mode' => 'auto_apply',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
        'is_formal' => false,
    ]);

    $generator = app(GenerateCharges::class);
    $asOf = CarbonImmutable::parse('2026-02-01');
    $generator->forObligation($formal, $asOf);
    $generator->forObligation($unaccepted, $asOf);

    expect($formal->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->firstOrFail()->status)->toBe(MovementStatus::Confirmed)
        ->and($unaccepted->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->exists())->toBeFalse();
});

test('grace days move the first accrual window from the opening movement', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Grace window',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'grace_days' => 5,
        'rate' => '0.01500000',
    ]);

    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::parse('2026-02-06'));
    $charge = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->firstOrFail();

    expect($charge->calculation['window_start'])->toBe('2026-01-06')
        ->and($charge->calculation['window_end'])->toBe('2026-02-06')
        ->and($charge->amount_minor)->toBe(15);
});

test('automatic proposals reserve lifetime cap across later generation runs', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Proposal cap',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
        'cap_minor' => 150,
    ]);

    $generator = app(GenerateCharges::class);
    $generator->forObligation($obligation, CarbonImmutable::parse('2026-02-01'));
    $generator->forObligation($obligation->fresh(), CarbonImmutable::parse('2026-03-01'));

    expect((int) $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->sum('amount_minor'))
        ->toBe(150)
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->count())
        ->toBe(2);
});

test('fixed total proposals confirm once and authenticated attestation auto applies once', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $createPromise = fn (string $name): Record => app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $name,
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $termsInput = [
        'currency' => 'MYR',
        'mode' => 'auto_propose',
        'kind' => 'profit',
        'rate' => '',
        'basis' => 'fixed_total',
        'period' => 'monthly',
        'graceDays' => 0,
        'cap' => '',
        'totalPayable' => '12.00',
        'penaltyKind' => 'none',
        'penaltyValue' => '',
        'allocationOrder' => 'charges_first',
        'isFormal' => false,
        'fixedTotalAgreedUpfront' => true,
    ];
    $proposalRecord = $createPromise('Fixed total proposal');
    $proposalObligation = $proposalRecord->obligations->firstOrFail();
    $proposalTerms = app(SaveChargeTerms::class)->handle(
        $user,
        $proposalObligation,
        SaveChargeTermsData::fromInput(array_replace($termsInput, ['isFormal' => true])),
    );
    app(GenerateCharges::class)->forObligation($proposalObligation, CarbonImmutable::now($profile->timezone));
    $proposal = $proposalObligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->firstOrFail();
    app(ConfirmProposedMovement::class)->handle($user, $proposal);
    app(GenerateCharges::class)->forObligation($proposalObligation, CarbonImmutable::now($profile->timezone));

    expect($proposal->fresh()->status)->toBe(MovementStatus::Confirmed)
        ->and($proposalTerms->fresh()->fixed_total_posted_at)->not->toBeNull()
        ->and($proposalObligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->count())->toBe(1);

    $acceptanceRecord = $createPromise('Fixed total acceptance');
    $acceptanceObligation = $acceptanceRecord->obligations->firstOrFail();
    $autoApplyTerms = app(SaveChargeTerms::class)->handle(
        $user,
        $acceptanceObligation,
        SaveChargeTermsData::fromInput(array_replace($termsInput, ['mode' => 'auto_apply', 'isFormal' => true])),
    );
    app(GenerateCharges::class)->forObligation($acceptanceObligation, CarbonImmutable::now($profile->timezone));
    $acceptedProfit = $acceptanceObligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->firstOrFail();

    expect($acceptedProfit->status)->toBe(MovementStatus::Confirmed)
        ->and($autoApplyTerms->fresh()->fixed_total_posted_at)->not->toBeNull()
        ->and($acceptanceObligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->count())->toBe(1);
});

test('fixed total proposals cannot confirm until current external terms are attested', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Unaccepted fixed total',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $termsInput = [
        'currency' => 'MYR',
        'mode' => 'auto_propose',
        'kind' => 'profit',
        'rate' => '',
        'basis' => 'fixed_total',
        'period' => 'monthly',
        'graceDays' => 0,
        'cap' => '',
        'totalPayable' => '12.00',
        'penaltyKind' => 'none',
        'penaltyValue' => '',
        'allocationOrder' => 'charges_first',
        'isFormal' => false,
        'fixedTotalAgreedUpfront' => true,
    ];
    $terms = app(SaveChargeTerms::class)->handle($user, $obligation, SaveChargeTermsData::fromInput($termsInput));
    $beforeBalance = app(OutstandingBalance::class)->forObligation($obligation)['MYR'];

    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::now($profile->timezone));
    $proposal = $obligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->firstOrFail();
    $balanceAfterProposal = app(OutstandingBalance::class)->forObligation($obligation->fresh())['MYR'];

    expect($proposal->status)->toBe(MovementStatus::Proposed)
        ->and((int) $proposal->amount_minor)->toBe(200)
        ->and($balanceAfterProposal)->toBe($beforeBalance)
        ->and($terms->fresh()->fixed_total_posted_at)->toBeNull()
        ->and(fn () => app(ConfirmProposedMovement::class)->handle($user, $proposal))->toThrow(ValidationException::class);

    app(SaveChargeTerms::class)->handle($user, $obligation, SaveChargeTermsData::fromInput(array_replace($termsInput, ['isFormal' => true])));
    expect($proposal->fresh()->status)->toBe(MovementStatus::Voided);
    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::now($profile->timezone));
    $proposal = $obligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->where('status', MovementStatus::Proposed->value)->firstOrFail();
    app(ConfirmProposedMovement::class)->handle($user, $proposal);

    expect($proposal->fresh()->status)->toBe(MovementStatus::Confirmed)
        ->and($terms->fresh()->fixed_total_posted_at)->not->toBeNull();
});

test('fixed total auto apply stays gated by current authenticated attestation', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $createObligation = function (string $partyName) use ($user, $profile): Obligation {
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => $partyName,
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
        ], 'MYR'));

        return $record->obligations->firstOrFail();
    };
    $unaccepted = $createObligation('Unaccepted auto apply');
    $unacceptedTerms = ObligationChargeTerm::factory()->create([
        'obligation_id' => $unaccepted->getKey(),
        'mode' => 'auto_apply',
        'kind' => 'profit',
        'basis' => 'fixed_total',
        'period' => 'monthly',
        'total_payable_minor' => 1200,
        'fixed_total_agreed_upfront_at' => now(),
    ]);
    $formal = $createObligation('Formal fixed total');
    $formalTerms = app(SaveChargeTerms::class)->handle($user, $formal, SaveChargeTermsData::fromInput([
        'currency' => 'MYR',
        'mode' => 'auto_apply',
        'kind' => 'profit',
        'rate' => '',
        'basis' => 'fixed_total',
        'period' => 'monthly',
        'graceDays' => 0,
        'cap' => '',
        'totalPayable' => '12.00',
        'penaltyKind' => 'none',
        'penaltyValue' => '',
        'allocationOrder' => 'charges_first',
        'isFormal' => true,
        'fixedTotalAgreedUpfront' => true,
    ]));

    app(GenerateCharges::class)->forObligation($unaccepted, CarbonImmutable::now($profile->timezone));
    app(GenerateCharges::class)->forObligation($formal, CarbonImmutable::now($profile->timezone));

    expect($unaccepted->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->exists())->toBeFalse()
        ->and($unacceptedTerms->fresh()->fixed_total_posted_at)->toBeNull()
        ->and($formal->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->firstOrFail()->status)->toBe(MovementStatus::Confirmed)
        ->and($formalTerms->fresh()->fixed_total_posted_at)->not->toBeNull();
});

test('changed charge terms void old proposals and only a current fixed total confirmation stamps posted time', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Changed fixed total',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $termsInput = [
        'currency' => 'MYR',
        'mode' => 'auto_propose',
        'kind' => 'profit',
        'rate' => '',
        'basis' => 'fixed_total',
        'period' => 'monthly',
        'graceDays' => 0,
        'cap' => '',
        'totalPayable' => '12.00',
        'penaltyKind' => 'none',
        'penaltyValue' => '',
        'allocationOrder' => 'charges_first',
        'isFormal' => true,
        'fixedTotalAgreedUpfront' => true,
    ];
    $terms = app(SaveChargeTerms::class)->handle($user, $obligation, SaveChargeTermsData::fromInput($termsInput));
    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::now($profile->timezone));
    $oldProposal = $obligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->firstOrFail();

    app(SaveChargeTerms::class)->handle($user, $obligation, SaveChargeTermsData::fromInput(array_replace($termsInput, ['totalPayable' => '15.00'])));

    $voidedProposal = $oldProposal->fresh();
    expect($voidedProposal->status)->toBe(MovementStatus::Voided)
        ->and($voidedProposal->void_reason)->toBe('Charge terms changed')
        ->and($voidedProposal->period_key)->toBeNull()
        ->and($terms->fresh()->fixed_total_posted_at)->toBeNull()
        ->and(fn () => app(ConfirmProposedMovement::class)->handle($user, $voidedProposal))->toThrow(ValidationException::class);

    app(GenerateCharges::class)->forObligation($obligation->fresh(), CarbonImmutable::now($profile->timezone));
    $freshProposal = $obligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->where('status', MovementStatus::Proposed->value)->firstOrFail();

    expect((int) $freshProposal->amount_minor)->toBe(500)
        ->and($freshProposal->period_key)->not->toBeNull()
        ->and($terms->fresh()->fixed_total_posted_at)->toBeNull()
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->count())->toBe(2);

    app(ConfirmProposedMovement::class)->handle($user, $freshProposal);

    expect($terms->fresh()->fixed_total_posted_at)->not->toBeNull()
        ->and($freshProposal->fresh()->status)->toBe(MovementStatus::Confirmed);
});

test('confirmation rejects a proposed charge when its calculation hash is stale', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Stale proposal terms',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $terms = ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.01000000',
    ]);
    $terms->forceFill(['terms_hash' => app(ChargeTermsHash::class)->forObligation($obligation->fresh())])->save();

    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::today($profile->timezone)->addMonthNoOverflow());
    $proposal = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->firstOrFail();
    $terms->forceFill(['rate' => '0.02000000'])->save();
    $terms->forceFill(['terms_hash' => app(ChargeTermsHash::class)->forObligation($obligation->fresh())])->save();

    expect(fn () => app(ConfirmProposedMovement::class)->handle($user, $proposal))->toThrow(ValidationException::class);

    expect($proposal->fresh()->status)->toBe(MovementStatus::Proposed)
        ->and($terms->fresh()->is_formal)->toBeFalse()
        ->and(app(OutstandingBalance::class)->forObligation($obligation->fresh())['MYR'])->toBe(10000);
});

test('monthly charge series return to the original month end after February clamps', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Month end anniversary',
        'direction' => Direction::Payable->value,
        'amount' => '1000.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-31']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.01500000',
    ]);

    $generated = app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::parse('2026-04-30'));
    $charges = $obligation->moneyMovements()
        ->where('entry', MoneyEntry::InterestCharge->value)
        ->reorder()
        ->oldest('occurred_on')
        ->get();

    expect($generated)->toBe(3)
        ->and($charges->pluck('calculation.window_end')->all())->toBe(['2026-02-28', '2026-03-31', '2026-04-30'])
        ->and($charges->pluck('amount_minor')->map(static fn (int $amount): int => $amount)->all())->toBe([1500, 1500, 1500]);
});

test('penalties are proposed and the due command is idempotent while skipping inactive obligations', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false, 'timezone' => 'UTC'])->save();
    $createPromise = fn (string $name): Obligation => app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $name,
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'))->obligations->firstOrFail();
    $open = $createPromise('Penalty proposal');
    $paused = $createPromise('Paused charges');
    $disputed = $createPromise('Disputed charges');
    $manual = $createPromise('Manual charges');
    $none = $createPromise('No charges');
    foreach ([$open, $paused, $disputed] as $obligation) {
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
    }
    $paused->forceFill(['status' => ObligationStatus::Paused])->save();
    $disputed->forceFill(['status' => ObligationStatus::Disputed])->save();
    $manualTerms = ObligationChargeTerm::factory()->create(['obligation_id' => $manual->getKey(), 'mode' => 'manual']);
    $noneTerms = ObligationChargeTerm::factory()->create(['obligation_id' => $none->getKey(), 'mode' => 'none']);
    expect($manualTerms->mode)->toBe('manual')->and($noneTerms->mode)->toBe('none');
    $before = app(OutstandingBalance::class)->forObligation($open)['MYR'];

    $this->artisan('charges:generate-due')->assertExitCode(0);
    $this->artisan('charges:generate-due')->assertExitCode(0);

    $penalty = $open->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->firstOrFail();
    expect($penalty->status)->toBe(MovementStatus::Proposed)
        ->and(app(OutstandingBalance::class)->forObligation($open->fresh())['MYR'])->toBe($before)
        ->and($open->moneyMovements()->whereNotNull('period_key')->count())->toBe(1)
        ->and($paused->moneyMovements()->whereNotNull('period_key')->count())->toBe(0)
        ->and($disputed->moneyMovements()->whereNotNull('period_key')->count())->toBe(0)
        ->and($manual->moneyMovements()->whereNotNull('period_key')->count())->toBe(0)
        ->and($none->moneyMovements()->whereNotNull('period_key')->count())->toBe(0);
});

test('schedule preview shows six projected periods and promise UI records fixed manual fees', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Charge preview',
        'direction' => Direction::Payable->value,
        'amount' => '1000.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-31']);
    $terms = new ObligationChargeTerm([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'profit',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.01500000',
        'allocation_order' => 'charges_first',
    ]);
    $preview = app(ChargeSchedulePreview::class)->forTerms(
        $obligation->fresh(),
        $terms,
        'MYR',
        CarbonImmutable::parse('2026-01-31'),
    );

    expect($preview)->toHaveCount(6)
        ->and($preview[0]['period_end'])->toBe('2026-02-28')
        ->and(array_column(array_slice($preview, 0, 3), 'period_end'))->toBe(['2026-02-28', '2026-03-31', '2026-04-30'])
        ->and($preview[0]['amount_minor'])->toBe(1500);

    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.01500000',
    ]);

    Livewire::actingAs($user)
        ->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->assertSee('Borrowed')
        ->assertSee('Remaining principal')
        ->assertSee('Interest charges are unavailable while this setting is on.')
        ->assertSee('Avoid interest (riba) and percentage penalties')
        ->assertDontSee('value="interest_charge"', false)
        ->assertDontSee('0.015')
        ->assertDontSee('Percent of overdue')
        ->set('manualChargeEntry', 'fee')
        ->set('manualChargeAmount', '25.00')
        ->call('recordManualCharge')
        ->assertHasNoErrors();

    expect($obligation->moneyMovements()->where('entry', MoneyEntry::Fee->value)->firstOrFail()->amount_minor)->toBe(2500)
        ->and(app(OutstandingBalance::class)->forObligation($obligation->fresh())['MYR'])->toBe(102500);
});

test('schedule preview matches the generator on a sub-minor partial window', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Tiny principal',
        'direction' => Direction::Payable->value,
        'amount' => '1.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-31']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.00010000',
        'allocation_order' => 'charges_first',
    ]);

    $preview = app(ChargeSchedulePreview::class)->forTerms(
        $obligation->fresh(),
        $obligation->fresh()->chargeTerms,
        'MYR',
        CarbonImmutable::parse('2026-03-15'),
    );
    $generated = app(GenerateCharges::class)->forObligation(
        $obligation->fresh(),
        CarbonImmutable::parse('2026-03-15'),
    );

    expect($preview)->toBe([])
        ->and($generated)->toBe(0)
        ->and($obligation->moneyMovements()->whereIn('entry', [MoneyEntry::InterestCharge->value, MoneyEntry::ProfitCharge->value])->count())->toBe(0);
});

test('interactive charge generation denies read-only members at the action boundary', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Shared charge record',
        'visibility' => RecordVisibility::Shared->value,
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $obligation = $record->obligations()->firstOrFail();
    ProfileMember::query()->forceCreate(['profile_id' => $profile->getKey(), 'user_id' => $viewer->getKey(), 'role' => MemberRole::Viewer, 'accepted_at' => now()]);

    Livewire::actingAs($viewer)
        ->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->call('generateChargesNow')
        ->assertForbidden();

    expect($obligation->moneyMovements()->count())->toBe(1);
});

test('live charge preview rejects malformed and disallowed unsaved terms without changing the ledger', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Preview validation',
        'direction' => Direction::Payable->value,
        'amount' => '1000.00',
    ], 'MYR'));
    $obligation = $record->obligations()->firstOrFail();
    $component = Livewire::actingAs($user)->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->set('chargeMode', 'auto_propose')
        ->set('chargeKind', 'interest')
        ->set('chargeBasis', 'flat')
        ->set('chargeRate', '1e-2')
        ->assertHasNoErrors()
        ->call('saveChargeTerms')
        ->assertHasErrors('rate');

    $profile->forceFill(['interest_free_mode' => true])->save();
    $query = app(ChargeSchedulePreview::class);
    $input = [
        'currency' => 'MYR', 'mode' => 'auto_propose', 'kind' => 'interest',
        'basis' => 'flat', 'period' => 'monthly', 'rate' => '0.01', 'graceDays' => 0,
        'penaltyKind' => 'none', 'allocationOrder' => 'charges_first',
        'isFormal' => false, 'fixedTotalAgreedUpfront' => false,
    ];
    expect($query->forDraft($obligation->fresh(), $input, now()))->toBe([])
        ->and($obligation->moneyMovements()->count())->toBe(1)
        ->and($obligation->chargeTerms()->exists())->toBeFalse();

    $profile->forceFill(['interest_free_mode' => false])->save();
    expect($query->forDraft($obligation->fresh(), $input, now()))->toHaveCount(6);
    expect($query->forDraft($obligation->fresh(), array_replace($input, ['cap' => 'invalid']), now()))->toBe([]);
});

test('balance breakdown nets reverse cash movements and signed reductions against the original direction', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $date = today($profile->timezone)->toDateString();
    $obligation = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Reversed balance breakdown',
        'direction' => Direction::Receivable->value,
        'amount' => '100.00',
    ], 'MYR'))->obligations()->sole();
    $writer = app(RecordMoneyMovement::class);
    $query = app(BalanceBreakdown::class);
    $writer->handle($user, $obligation, RecordMovementData::confirmed(12500, 'MYR', MoneyEntry::Collection, $date, allowOverpayment: true));

    expect($query->forCurrency($obligation, 'MYR')['settled_total'])->toBe(12500)
        ->and(app(OutstandingBalance::class)->forObligation($obligation)['MYR'])->toBe(-2500);

    $writer->handle($user, $obligation, RecordMovementData::confirmed(1000, 'MYR', MoneyEntry::Forgiveness, $date));
    $writer->handle($user, $obligation, RecordMovementData::settlement(1500, 'MYR', $date));

    expect($query->forCurrency($obligation, 'MYR'))->toBe([
        'principal_in' => 10000,
        'charges_in' => 0,
        'settled_total' => 10000,
        'unpaid_charges' => 0,
        'unpaid_principal' => 0,
    ])->and(app(OutstandingBalance::class)->forObligation($obligation)['MYR'])->toBe(0);
});

test('balance breakdown preserves the outstanding principal when net settlement is negative', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $date = today($profile->timezone)->toDateString();
    $obligation = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Additional net outflow',
        'direction' => Direction::Receivable->value,
        'amount' => '100.00',
    ], 'MYR'))->obligations()->sole();
    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(500, 'MYR', MoneyEntry::Payment, $date));

    expect(app(BalanceBreakdown::class)->forCurrency($obligation, 'MYR'))->toBe([
        'principal_in' => 10000,
        'charges_in' => 0,
        'settled_total' => -500,
        'unpaid_charges' => 0,
        'unpaid_principal' => 10500,
    ])->and(app(OutstandingBalance::class)->forObligation($obligation)['MYR'])->toBe(10500);
});

test('automatic accrual and preview do not treat a refund balance as debt in the original direction', function (Direction $direction) {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Overpaid original principal',
        'direction' => $direction->value,
        'amount' => '10.00',
        'dueOn' => '2026-01-31',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    $terms = ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
        'penalty_kind' => 'percent_of_overdue',
        'penalty_value' => 500,
    ]);
    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(
        1500,
        'MYR',
        $direction === Direction::Payable ? MoneyEntry::Payment : MoneyEntry::Collection,
        today($profile->timezone)->toDateString(),
        allowOverpayment: true,
    ));
    $obligation->refresh();
    $asOf = CarbonImmutable::parse('2026-03-01');

    expect(app(OutstandingBalance::class)->forObligation($obligation)['MYR'])->toBe(-500)
        ->and($obligation->status)->toBe(ObligationStatus::Open)
        ->and(app(GenerateCharges::class)->forObligation($obligation, $asOf))->toBe(0)
        ->and(app(ChargeSchedulePreview::class)->forTerms($obligation, $terms, 'MYR', $asOf))->toBe([])
        ->and($obligation->moneyMovements()->count())->toBe(2)
        ->and($terms->fresh()->last_charge_on)->toBeNull();
})->with([Direction::Payable, Direction::Receivable]);

test('confirmation rechecks the current interest-free guard for previously generated proposals', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Guard changed after proposal',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'dueOn' => '2026-01-31',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
        'penalty_kind' => 'percent_of_overdue',
        'penalty_value' => 500,
    ]);
    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::parse('2026-02-01'));
    $interest = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->sole();
    $penalty = $obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->sole();
    $profile->forceFill(['interest_free_mode' => true])->save();

    foreach ([$interest, $penalty] as $proposal) {
        expect(fn () => app(ConfirmProposedMovement::class)->handle($user, $proposal))->toThrow(ValidationException::class)
            ->and($proposal->fresh()->status)->toBe(MovementStatus::Proposed);
    }
    expect(app(OutstandingBalance::class)->forObligation($obligation->fresh())['MYR'])->toBe(1000);

    $profile->forceFill(['interest_free_mode' => false])->save();
    app(ConfirmProposedMovement::class)->handle($user, $interest);
    expect($interest->fresh()->status)->toBe(MovementStatus::Confirmed)
        ->and(app(OutstandingBalance::class)->forObligation($obligation->fresh())['MYR'])->toBe(1100);
});

test('charge proposals cannot be confirmed after the promise becomes ineligible', function (string $change) {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Charge eligibility',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'dueOn' => '2026-01-31',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    $terms = ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
    ]);
    $asOf = CarbonImmutable::parse('2026-02-01');
    app(GenerateCharges::class)->forObligation($obligation, $asOf);
    $proposal = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->sole();

    match ($change) {
        'paused' => $obligation->forceFill(['status' => ObligationStatus::Paused])->save(),
        'disputed' => $obligation->forceFill(['status' => ObligationStatus::Disputed])->save(),
        'record archived' => $record->forceFill(['is_archived' => true])->save(),
        'profile archived' => $profile->forceFill(['is_archived' => true])->save(),
        'settled', 'refund' => app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(
            $change === 'settled' ? 1000 : 1500, 'MYR', MoneyEntry::Payment, today($profile->timezone)->toDateString(), allowOverpayment: true,
        )),
    };

    $balance = app(OutstandingBalance::class)->forObligation($obligation->fresh());
    expect(fn () => app(ConfirmProposedMovement::class)->handle($user, $proposal))->toThrow(
        $change === 'profile archived' ? AuthorizationException::class : ValidationException::class,
    )->and($proposal->fresh()->status)->toBe(MovementStatus::Proposed)
        ->and(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe($balance)
        ->and(app(GenerateCharges::class)->forObligation($obligation->fresh(), $asOf->addMonth()))->toBe(0)
        ->and(app(ChargeSchedulePreview::class)->forTerms($obligation->fresh(), $terms->fresh(), 'MYR', $asOf))->toBe([]);
})->with(['paused', 'disputed', 'record archived', 'profile archived', 'settled', 'refund']);

test('changing the due date invalidates a pending penalty and permits a new eligible proposal', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Penalty due date',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'dueOn' => '2026-01-31',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
        'penalty_kind' => 'percent_of_overdue',
        'penalty_value' => 500,
    ]);
    $asOf = CarbonImmutable::parse('2026-02-01');
    app(GenerateCharges::class)->forObligation($obligation, $asOf);
    $oldPenalty = $obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->sole();

    app(UpdatePromiseDetails::class)->handle($user, $record, UpdatePromiseDetailsData::fromInput([
        'recordId' => $record->getKey(),
        'obligationId' => $obligation->getKey(),
        'title' => $record->title,
        'dueOn' => '2026-03-01',
    ]));
    expect($oldPenalty->fresh()->status)->toBe(MovementStatus::Voided)
        ->and($oldPenalty->fresh()->period_key)->toBeNull()
        ->and(fn () => app(ConfirmProposedMovement::class)->handle($user, $oldPenalty))->toThrow(ValidationException::class);
    app(GenerateCharges::class)->forObligation($obligation->fresh(), $asOf);
    expect($obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->where('status', MovementStatus::Proposed->value)->count())->toBe(0);
    app(GenerateCharges::class)->forObligation($obligation->fresh(), CarbonImmutable::parse('2026-03-02'));
    $newPenalty = $obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->where('status', MovementStatus::Proposed->value)->sole();

    expect($newPenalty->calculation['due_on'])->toBe('2026-03-01');
    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement(100, 'MYR', today($profile->timezone)->toDateString()));
    expect(fn () => app(ConfirmProposedMovement::class)->handle($user, $newPenalty))->toThrow(ValidationException::class)
        ->and($newPenalty->fresh()->status)->toBe(MovementStatus::Proposed);
    app(GenerateCharges::class)->forObligation($obligation->fresh(), CarbonImmutable::parse('2026-03-02'));
    $recalculated = $obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->where('status', MovementStatus::Proposed->value)->sole();

    expect($newPenalty->fresh()->status)->toBe(MovementStatus::Voided)
        ->and($recalculated->amount_minor)->toBe(45)
        ->and($recalculated->calculation['overdue_balance_minor'])->toBe(900);
    app(ConfirmProposedMovement::class)->handle($user, $recalculated);
    expect($recalculated->fresh()->status)->toBe(MovementStatus::Confirmed);
});

test('principal changes release stale accrual reservations and preserve dismissal until calculation context changes', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Principal correction',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'dueOn' => '2026-01-31',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    $terms = ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
        'cap_minor' => 150,
    ]);
    $date = CarbonImmutable::parse('2026-02-01');
    app(GenerateCharges::class)->forObligation($obligation, $date);
    $old = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->sole();
    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(500, 'MYR', MoneyEntry::Advance, '2026-01-01'));

    expect($old->fresh()->status)->toBe(MovementStatus::Voided)
        ->and($old->fresh()->period_key)->toBeNull()
        ->and($terms->fresh()->last_charge_on)->toBeNull();
    app(GenerateCharges::class)->forObligation($obligation->fresh(), $date);
    $current = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->where('status', MovementStatus::Proposed->value)->sole();
    expect($current->amount_minor)->toBe(150);
    app(DismissProposedMovement::class)->handle($user, $current);
    app(GenerateCharges::class)->forObligation($obligation->fresh(), $date);
    expect($obligation->moneyMovements()->where('status', MovementStatus::Proposed->value)->exists())->toBeFalse();
    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(500, 'MYR', MoneyEntry::Advance, '2026-01-01'));
    app(GenerateCharges::class)->forObligation($obligation->fresh(), $date);
    expect($current->fresh()->period_key)->toBeNull()
        ->and($current->fresh()->void_reason)->toBe('Dismissed proposal')
        ->and($obligation->moneyMovements()->where('status', MovementStatus::Proposed->value)->sole()->amount_minor)->toBe(150);
});

test('future dates and archived promises cannot mutate confirmed money history', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Immutable history',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $writer = app(RecordMoneyMovement::class);
    expect(fn () => $writer->handle($user, $obligation, RecordMovementData::confirmed(100, 'MYR', MoneyEntry::Fee, today($profile->timezone)->addDay()->toDateString())))->toThrow(ValidationException::class);
    $record->forceFill(['is_archived' => true])->save();
    expect(fn () => $writer->handle($user, $obligation, RecordMovementData::settlement(100, 'MYR', today($profile->timezone)->toDateString())))->toThrow(ValidationException::class)
        ->and($obligation->moneyMovements()->count())->toBe(1)
        ->and(app(OutstandingBalance::class)->forObligation($obligation->fresh())['MYR'])->toBe(1000);
});

test('a dismissed penalty is not recreated unchanged but a material balance change permits a fresh proposal', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Dismissed penalty',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'dueOn' => '2026-01-31',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
        'penalty_kind' => 'percent_of_overdue',
        'penalty_value' => 500,
    ]);
    $date = CarbonImmutable::parse('2026-02-01');
    app(GenerateCharges::class)->forObligation($obligation, $date);
    $penalty = $obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->sole();
    app(DismissProposedMovement::class)->handle($user, $penalty);
    app(GenerateCharges::class)->forObligation($obligation->fresh(), $date);
    expect($obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->count())->toBe(1)
        ->and($penalty->fresh()->period_key)->not->toBeNull();
    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement(100, 'MYR', today($profile->timezone)->toDateString()));
    app(GenerateCharges::class)->forObligation($obligation->fresh(), $date);

    expect($penalty->fresh()->period_key)->toBeNull()
        ->and($penalty->fresh()->status)->toBe(MovementStatus::Voided)
        ->and($penalty->fresh()->void_reason)->toBe('Dismissed proposal')
        ->and($obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->where('status', MovementStatus::Proposed->value)->sole()->amount_minor)->toBe(45);
});

test('lifetime charge cap includes manual fees and generated penalties as well as accrual proposals', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Shared lifetime cap',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'dueOn' => '2026-01-31',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    ObligationChargeTerm::factory()->create([
        'obligation_id' => $obligation->getKey(),
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'basis' => 'flat',
        'period' => 'monthly',
        'rate' => '0.10000000',
        'cap_minor' => 160,
        'penalty_kind' => 'fixed',
        'penalty_value' => 80,
    ]);
    $writer = app(RecordMoneyMovement::class);
    $writer->handle($user, $obligation, RecordMovementData::confirmed(20, 'MYR', MoneyEntry::Fee, '2026-01-01'));
    app(GenerateCharges::class)->forObligation($obligation->fresh(), CarbonImmutable::parse('2026-02-01'));
    $penalty = $obligation->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->sole();
    $interest = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->sole();
    expect($penalty->amount_minor)->toBe(40)
        ->and($penalty->calculation['cap_applied'])->toBeTrue()
        ->and($interest->amount_minor)->toBe(100)
        ->and(fn () => $writer->handle($user, $obligation, RecordMovementData::confirmed(1, 'MYR', MoneyEntry::Fee, '2026-02-01')))->toThrow(ValidationException::class);
    app(ConfirmProposedMovement::class)->handle($user, $interest);
    app(ConfirmProposedMovement::class)->handle($user, $penalty);

    expect(app(OutstandingBalance::class)->forObligation($obligation->fresh())['MYR'])->toBe(1160);
});

test('changing charge terms cannot create accruals over confirmed historical windows', function (string $kind, string $period, int $graceDays, string $newRate, string $newEnd, int $amount) {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Non-overlapping accruals',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    $input = [
        'currency' => 'MYR',
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'rate' => '0.10000000',
        'basis' => 'flat',
        'period' => 'monthly',
        'graceDays' => 0,
        'cap' => '',
        'totalPayable' => '',
        'penaltyKind' => 'none',
        'penaltyValue' => '',
        'allocationOrder' => 'charges_first',
        'isFormal' => false,
        'fixedTotalAgreedUpfront' => false,
    ];
    $save = app(SaveChargeTerms::class);
    $generate = app(GenerateCharges::class);
    $save->handle($user, $obligation, SaveChargeTermsData::fromInput($input));
    $generate->forObligation($obligation, CarbonImmutable::parse('2026-02-01'));
    $historic = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->sole();
    app(ConfirmProposedMovement::class)->handle($user, $historic);

    $terms = $save->handle($user, $obligation, SaveChargeTermsData::fromInput(array_replace($input, [
        'kind' => $kind,
        'period' => $period,
        'graceDays' => $graceDays,
        'rate' => $newRate,
    ])));
    $preview = app(ChargeSchedulePreview::class)->forTerms($obligation->fresh(), $terms, 'MYR', CarbonImmutable::parse('2026-02-01'));
    expect($preview[0]['period_start'])->toBe('2026-02-01')
        ->and($preview[0]['period_end'])->toBe($newEnd)
        ->and($preview[0]['amount_minor'])->toBe($amount);
    $generate->forObligation($obligation->fresh(), CarbonImmutable::parse($newEnd));
    $generate->forObligation($obligation->fresh(), CarbonImmutable::parse($newEnd));

    $new = $obligation->moneyMovements()->where('status', MovementStatus::Proposed->value)->sole();
    expect($historic->fresh()->amount_minor)->toBe(100)
        ->and($historic->fresh()->status)->toBe(MovementStatus::Confirmed)
        ->and($new->calculation['window_start'])->toBe('2026-02-01')
        ->and($new->calculation['window_end'])->toBe($newEnd)
        ->and($new->amount_minor)->toBe($amount)
        ->and($obligation->moneyMovements()->count())->toBe(3);
})->with([
    'changed kind and period' => ['profit', 'daily', 0, '0.01000000', '2026-02-02', 10],
    'changed kind only' => ['profit', 'monthly', 0, '0.10000000', '2026-03-01', 100],
    'shifted anniversary' => ['interest', 'monthly', 14, '0.10000000', '2026-02-15', 45],
]);

test('a posted fixed total cannot be replaced with accrual terms', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Posted fixed total',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    $fixedInput = [
        'currency' => 'MYR',
        'mode' => 'auto_propose',
        'kind' => 'profit',
        'rate' => '',
        'basis' => 'fixed_total',
        'period' => 'monthly',
        'graceDays' => 0,
        'cap' => '',
        'totalPayable' => '12.00',
        'penaltyKind' => 'none',
        'penaltyValue' => '',
        'allocationOrder' => 'charges_first',
        'isFormal' => true,
        'fixedTotalAgreedUpfront' => true,
    ];
    app(SaveChargeTerms::class)->handle($user, $obligation, SaveChargeTermsData::fromInput($fixedInput));
    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::parse('2026-02-01'));
    $posted = $obligation->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->sole();
    app(ConfirmProposedMovement::class)->handle($user, $posted);
    expect($posted->fresh()->status)->toBe(MovementStatus::Confirmed);

    try {
        app(SaveChargeTerms::class)->handle($user, $obligation->fresh(), SaveChargeTermsData::fromInput(array_replace($fixedInput, [
            'kind' => 'interest',
            'rate' => '0.10000000',
            'basis' => 'flat',
            'totalPayable' => '',
            'isFormal' => false,
            'fixedTotalAgreedUpfront' => false,
        ])));
        $this->fail('Replacing a posted fixed total with accrual terms must fail.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['chargeTerms'][0])->toBe('The fixed total is already posted and cannot be replaced with accrual terms.');
    }

    expect($obligation->chargeTerms()->sole()->basis)->toBe('fixed_total')
        ->and($obligation->moneyMovements()->count())->toBe(2);
});

test('confirmed accrual charges cannot be replaced with fixed total terms', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Confirmed accruals',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $obligation->moneyMovements()->where('entry', MoneyEntry::OpeningBalance->value)->update(['occurred_on' => '2026-01-01']);
    $accrualInput = [
        'currency' => 'MYR',
        'mode' => 'auto_propose',
        'kind' => 'interest',
        'rate' => '0.10000000',
        'basis' => 'flat',
        'period' => 'monthly',
        'graceDays' => 0,
        'cap' => '',
        'totalPayable' => '',
        'penaltyKind' => 'none',
        'penaltyValue' => '',
        'allocationOrder' => 'charges_first',
        'isFormal' => false,
        'fixedTotalAgreedUpfront' => false,
    ];
    app(SaveChargeTerms::class)->handle($user, $obligation, SaveChargeTermsData::fromInput($accrualInput));
    app(GenerateCharges::class)->forObligation($obligation, CarbonImmutable::parse('2026-02-01'));
    $accrual = $obligation->moneyMovements()->where('entry', MoneyEntry::InterestCharge->value)->sole();
    app(ConfirmProposedMovement::class)->handle($user, $accrual);
    expect($accrual->fresh()->status)->toBe(MovementStatus::Confirmed);

    try {
        app(SaveChargeTerms::class)->handle($user, $obligation->fresh(), SaveChargeTermsData::fromInput(array_replace($accrualInput, [
            'kind' => 'profit',
            'rate' => '',
            'basis' => 'fixed_total',
            'totalPayable' => '12.00',
            'isFormal' => true,
            'fixedTotalAgreedUpfront' => true,
        ])));
        $this->fail('Replacing confirmed accruals with fixed total terms must fail.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['chargeTerms'][0])->toBe('Accrued charges are already confirmed and cannot be replaced with fixed total terms.');
    }

    expect($obligation->chargeTerms()->sole()->basis)->toBe('flat')
        ->and($obligation->moneyMovements()->count())->toBe(2);
});

test('manual charge generation stamps the authorized initiator while scheduled generation carries no user recorder', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $editor = User::factory()->create();
    ProfileMember::forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $make = function (string $partyName) use ($owner, $profile): Obligation {
        $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
            'partyName' => $partyName,
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
            'dueOn' => today($profile->timezone)->subDays(2)->toDateString(),
            'visibility' => RecordVisibility::Shared->value,
        ], 'MYR'));
        $obligation = $record->obligations->firstOrFail();
        ObligationChargeTerm::factory()->create([
            'obligation_id' => $obligation->getKey(),
            'mode' => 'auto_propose',
            'kind' => 'interest',
            'basis' => 'flat',
            'period' => 'daily',
            'rate' => '0.01000000',
            'penalty_kind' => 'fixed',
            'penalty_value' => 100,
            'last_charge_on' => today($profile->timezone),
            'next_charge_on' => today($profile->timezone)->addDay(),
        ]);

        return $obligation;
    };
    $manual = $make('Manual generation');
    $scheduled = $make('Scheduled generation');
    $today = CarbonImmutable::now($profile->timezone);

    app(GenerateCharges::class)->forObligation($manual, $today, $editor);
    app(GenerateCharges::class)->forObligation($scheduled, $today);

    $manualPenalty = $manual->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->firstOrFail();
    $scheduledPenalty = $scheduled->moneyMovements()->where('entry', MoneyEntry::Penalty->value)->firstOrFail();

    expect($manualPenalty->recorded_by)->toBe($editor->getKey())
        ->and($manualPenalty->calculation['generated_by'])->toBe('user')
        ->and($scheduledPenalty->recorded_by)->toBeNull()
        ->and($scheduledPenalty->calculation['generated_by'])->toBe('scheduler');

    $manualActivity = ActivityEntry::query()
        ->where('action', 'charge_proposed')->where('subject_id', $manualPenalty->getKey())->firstOrFail();
    $scheduledActivity = ActivityEntry::query()
        ->where('action', 'charge_proposed')->where('subject_id', $scheduledPenalty->getKey())->firstOrFail();
    expect($manualActivity->actor_user_id)->toBe($editor->getKey())
        ->and($scheduledActivity->actor_user_id)->toBeNull();
});

test('manual auto-apply stamps the initiator while scheduled auto-apply stays system-attributed', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false])->save();
    $editor = User::factory()->create();
    ProfileMember::forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $make = function (string $partyName) use ($owner, $profile): Obligation {
        $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
            'partyName' => $partyName,
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
            'visibility' => RecordVisibility::Shared->value,
        ], 'MYR'));
        $obligation = $record->obligations->firstOrFail();
        app(SaveChargeTerms::class)->handle($owner, $obligation, SaveChargeTermsData::fromInput([
            'currency' => 'MYR',
            'mode' => 'auto_apply',
            'kind' => 'profit',
            'rate' => '',
            'basis' => 'fixed_total',
            'period' => 'monthly',
            'graceDays' => 0,
            'cap' => '',
            'totalPayable' => '12.00',
            'penaltyKind' => 'none',
            'penaltyValue' => '',
            'allocationOrder' => 'charges_first',
            'isFormal' => true,
            'fixedTotalAgreedUpfront' => true,
        ]));

        return $obligation;
    };
    $manual = $make('Manual auto apply');
    $scheduled = $make('Scheduled auto apply');
    $today = CarbonImmutable::now($profile->timezone);

    app(GenerateCharges::class)->forObligation($manual, $today, $editor);
    app(GenerateCharges::class)->forObligation($scheduled, $today);

    $manualCharge = $manual->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->firstOrFail();
    $scheduledCharge = $scheduled->moneyMovements()->where('entry', MoneyEntry::ProfitCharge->value)->firstOrFail();

    expect($manualCharge->status)->toBe(MovementStatus::Confirmed)
        ->and($manualCharge->recorded_by)->toBe($editor->getKey())
        ->and($manualCharge->calculation['generated_by'])->toBe('user')
        ->and($scheduledCharge->status)->toBe(MovementStatus::Confirmed)
        ->and($scheduledCharge->recorded_by)->toBeNull()
        ->and($scheduledCharge->calculation['generated_by'])->toBe('scheduler');

    $manualActivity = ActivityEntry::query()
        ->where('action', 'charge_auto_applied')->where('subject_id', $manualCharge->getKey())->firstOrFail();
    $scheduledActivity = ActivityEntry::query()
        ->where('action', 'charge_auto_applied')->where('subject_id', $scheduledCharge->getKey())->firstOrFail();
    expect($manualActivity->actor_user_id)->toBe($editor->getKey())
        ->and($scheduledActivity->actor_user_id)->toBeNull();
});
