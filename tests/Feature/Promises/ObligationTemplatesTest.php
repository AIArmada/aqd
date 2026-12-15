<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Obligations\ObligationTemplates;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

test('every wave template exists once and reuses canonical primitives', function () {
    $expected = [
        'rent' => [ObligationKind::Recurring, SubjectType::Money],
        'loan' => [ObligationKind::Fixed, SubjectType::Money],
        'shared_expenses' => [ObligationKind::Fixed, SubjectType::Money],
        'recurring_allowance' => [ObligationKind::Recurring, SubjectType::Money],
        'dues' => [ObligationKind::Recurring, SubjectType::Money],
        'refund' => [ObligationKind::Fixed, SubjectType::Money],
        'reimbursement' => [ObligationKind::Fixed, SubjectType::Money],
        'entrusted_money' => [ObligationKind::Fixed, SubjectType::Money],
        'deposit' => [ObligationKind::Fixed, SubjectType::Money],
        'guarantee' => [ObligationKind::Contingent, SubjectType::Money],
        'maintenance' => [ObligationKind::Conditional, SubjectType::Money],
        'milestone' => [ObligationKind::Conditional, SubjectType::Money],
        'item_borrowed' => [ObligationKind::Fixed, SubjectType::Quantity],
        'entrusted_property' => [ObligationKind::Fixed, SubjectType::Quantity],
        'work' => [ObligationKind::Fixed, SubjectType::Commitment],
        'religious_obligation' => [ObligationKind::Fixed, SubjectType::Commitment],
        'self_commitment' => [ObligationKind::Fixed, SubjectType::Commitment],
    ];

    expect(ObligationTemplates::keys())->toBe(array_keys($expected));

    foreach ($expected as $key => [$kind, $subject]) {
        $template = ObligationTemplates::find($key);
        expect($template)->not->toBeNull()
            ->and($template['kind'])->toBe($kind)
            ->and($template['subject_type'])->toBe($subject)
            ->and(__($template['label']))->not->toBe($template['label']);
    }
});

test('template defaults fill blanks and explicit input always wins', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'template' => 'guarantee',
        'partyName' => 'Guaranteed seller',
        'direction' => Direction::Receivable->value,
        'amount' => '250.00',
        'activationNote' => 'Only if the seller defaults.',
    ], 'MYR'));

    $obligation = $record->obligations->sole();
    expect($obligation->kind)->toBe(ObligationKind::Contingent)
        ->and($obligation->isActive())->toBeFalse()
        ->and($obligation->activation_note)->toBe('Only if the seller defaults.')
        ->and($record->title)->toBe('Guarantee');

    $explicit = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'template' => 'loan',
        'partyName' => 'Explicit lender',
        'direction' => Direction::Payable->value,
        'amount' => '90.00',
        'purpose' => 'School fees',
        'kind' => ObligationKind::Conditional->value,
    ], 'MYR'));

    expect($explicit->title)->toBe('School fees')
        ->and($explicit->obligations->sole()->kind)->toBe(ObligationKind::Conditional);
});

test('non-money templates create quantity and commitment records without inventing money', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    $item = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'template' => 'item_borrowed',
        'partyName' => 'Neighbour',
        'direction' => Direction::Payable->value,
        'quantityName' => 'Ladder',
        'quantityTotal' => '1',
        'quantityUnit' => 'unit',
    ], 'MYR'));
    $itemObligation = $item->obligations->sole();
    expect($itemObligation->subject_type)->toBe(SubjectType::Quantity)
        ->and($itemObligation->moneySubject)->toBeNull();

    $work = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'template' => 'religious_obligation',
        'partyName' => 'Self',
        'direction' => Direction::Payable->value,
        'doneCriteria' => 'Completed by the recorded date.',
    ], 'MYR'));
    $workObligation = $work->obligations->sole();
    expect($workObligation->subject_type)->toBe(SubjectType::Commitment)
        ->and($workObligation->moneySubject)->toBeNull()
        ->and($work->title)->toBe('Religious obligation');
});

test('recurring templates still require an explicit recurrence amount and start', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    expect(fn () => app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'template' => 'rent',
        'partyName' => 'Landlord',
        'direction' => Direction::Payable->value,
        'amount' => '1200.00',
    ], 'MYR')))->toThrow(ValidationException::class);

    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'template' => 'rent',
        'partyName' => 'Landlord',
        'direction' => Direction::Payable->value,
        'amount' => '1200.00',
        'recurrenceAmount' => '1200.00',
        'recurrenceStartOn' => today($profile->timezone)->toDateString(),
    ], 'MYR'));

    $obligation = $record->obligations->sole();
    expect($obligation->kind)->toBe(ObligationKind::Recurring)
        ->and($obligation->recurrence->frequency->value)->toBe('monthly')
        ->and($obligation->recurrence->occurrence_amount_minor)->toBe(120000);
});

test('unknown templates are rejected', function () {
    expect(fn () => CreatePromiseData::fromInput([
        'template' => 'not_a_template',
        'partyName' => 'Someone',
        'direction' => Direction::Payable->value,
        'amount' => '1.00',
    ], 'MYR'))->toThrow(ValidationException::class);
});
