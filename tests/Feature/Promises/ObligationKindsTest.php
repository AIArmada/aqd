<?php

use App\Features\PromiseTracker\Actions\Data\ActivateObligationData;
use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\SaveChargeTermsData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Obligations\ActivateObligation;
use App\Features\PromiseTracker\Actions\Obligations\GenerateOccurrences;
use App\Features\PromiseTracker\Actions\Obligations\SaveChargeTerms;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Queries\CashFlowForecast;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\PartyExposure;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: Obligation} */
function okPromise(User $user, string $party, string $amount, array $extra = []): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput(array_merge([
        'partyName' => $party,
        'direction' => Direction::Payable->value,
        'amount' => $amount,
    ], $extra), 'MYR'));

    return [$record, $record->obligations->firstOrFail()];
}

function okToday(User $user): CarbonImmutable
{
    return CarbonImmutable::today($user->financialProfiles()->firstOrFail()->timezone);
}

test('conditional promises stay out of planning until activated', function () {
    $user = User::factory()->create();
    $today = okToday($user);
    [, $conditional] = okPromise($user, 'Guarantor', '1000.00', [
        'dueOn' => $today->addDays(5)->toDateString(),
        'kind' => ObligationKind::Conditional->value,
        'activationNote' => 'Activates if the primary borrower defaults.',
    ]);

    expect($conditional->kind)->toBe(ObligationKind::Conditional)
        ->and($conditional->isActive())->toBeFalse()
        ->and($conditional->activation_note)->toBe('Activates if the primary borrower defaults.');

    $profile = $user->financialProfiles()->firstOrFail();
    $party = $profile->parties()->where('display_name', 'Guarantor')->firstOrFail();
    $before = app(PartyExposure::class)->forParty($party, $user);

    expect($before['to_pay'])->toBe([])
        ->and($before['inactive'])->toBe(['MYR' => 100000])
        ->and($before['inactive_count'])->toBe(1);

    app(ActivateObligation::class)->handle($user, $conditional, ActivateObligationData::fromInput(['note' => 'Borrower defaulted.']));

    $after = app(PartyExposure::class)->forParty($party, $user);

    expect($after['to_pay'])->toBe(['MYR' => 100000])
        ->and($after['inactive'])->toBe([])
        ->and($conditional->fresh()->activated_at)->not->toBeNull();
});

test('activation is explicit and rejects fixed promises and repeats', function () {
    $user = User::factory()->create();
    [, $fixed] = okPromise($user, 'Lender', '100.00');
    [, $contingent] = okPromise($user, 'Backed friend', '200.00', ['kind' => ObligationKind::Contingent->value]);

    expect(fn () => app(ActivateObligation::class)->handle($user, $fixed, ActivateObligationData::fromInput([])))->toThrow(ValidationException::class);

    app(ActivateObligation::class)->handle($user, $contingent, ActivateObligationData::fromInput([]));

    expect($contingent->fresh()->isActive())->toBeTrue()
        ->and(fn () => app(ActivateObligation::class)->handle($user, $contingent, ActivateObligationData::fromInput([])))->toThrow(ValidationException::class);
});

test('recurring schedules generate dated occurrences exactly once', function () {
    $user = User::factory()->create();
    $today = okToday($user);
    [, $parent] = okPromise($user, 'Tenant', '500.00', [
        'direction' => Direction::Receivable->value,
        'kind' => ObligationKind::Recurring->value,
        'recurrenceFrequency' => 'monthly',
        'recurrenceInterval' => 1,
        'recurrenceAmount' => '500.00',
        'recurrenceStartOn' => $today->toDateString(),
        'recurrenceEndOn' => $today->addMonthsNoOverflow(2)->toDateString(),
    ]);

    expect($parent->moneyMovements()->count())->toBe(0)
        ->and($parent->moneySubject->currency)->toBe('MYR');

    $created = app(GenerateOccurrences::class)->handle($user, $parent);

    expect($created)->toHaveCount(3)
        ->and($created[0]->occurrence_sequence)->toBe(1)
        ->and($created[0]->due_on->toDateString())->toBe($today->toDateString())
        ->and($created[2]->due_on->toDateString())->toBe($today->addMonthsNoOverflow(2)->toDateString())
        ->and($created[0]->kind)->toBe(ObligationKind::Fixed);

    $balances = app(OutstandingBalance::class)->forObligations(collect($created));

    expect($balances[(string) $created[0]->getKey()])->toBe(['MYR' => 50000]);

    $again = app(GenerateOccurrences::class)->handle($user, $parent);

    expect($again)->toBe([])
        ->and($parent->occurrences()->count())->toBe(3)
        ->and($parent->recurrence->fresh()->generated_through_sequence)->toBe(3);
});

test('recurring schedules carry no balance and reject movements and charges', function () {
    $user = User::factory()->create();
    $today = okToday($user);
    [, $parent] = okPromise($user, 'Tenant', '500.00', [
        'direction' => Direction::Receivable->value,
        'kind' => ObligationKind::Recurring->value,
        'recurrenceFrequency' => 'weekly',
        'recurrenceInterval' => 2,
        'recurrenceAmount' => '100.00',
        'recurrenceStartOn' => $today->toDateString(),
    ]);

    expect(fn () => app(RecordMoneyMovement::class)->handle($user, $parent, RecordMovementData::settlement(100, 'MYR', $today->toDateString())))->toThrow(ValidationException::class)
        ->and(fn () => app(SaveChargeTerms::class)->handle($user, $parent, SaveChargeTermsData::fromInput([
            'kind' => 'interest',
            'basis' => 'reducing_simple',
            'period' => 'monthly',
            'rate' => '0.01',
        ], 'MYR')))->toThrow(ValidationException::class);
});

test('unactivated promises never enter the cash forecast', function () {
    $user = User::factory()->create();
    $today = okToday($user);
    $profile = $user->financialProfiles()->firstOrFail();
    okPromise($user, 'Maybe lender', '900.00', [
        'dueOn' => $today->addDays(2)->toDateString(),
        'kind' => ObligationKind::Conditional->value,
    ]);
    $period = app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => $today->toDateString(),
        'endsOn' => $today->addDays(30)->toDateString(),
        'income' => '0',
        'essentials' => '0',
        'reserve' => '0',
        'currency' => 'MYR',
    ]));

    $forecast = app(CashFlowForecast::class)->forPeriod($user, $period);

    expect($forecast['total_required_minor'])->toBe(0)
        ->and($forecast['feasible'])->toBeTrue();
});
