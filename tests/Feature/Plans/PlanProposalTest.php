<?php

use App\Features\PromiseTracker\Actions\Data\AddBudgetIncomeData;
use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Plans\AddBudgetIncome;
use App\Features\PromiseTracker\Actions\Plans\CreateBudgetPeriod;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\EntryPoints\Livewire\Plans\Show;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('recovery shortfall prepares an unsent draft pause proposal from the plan page', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $today = CarbonImmutable::today($profile->timezone);

    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Landlord',
        'direction' => Direction::Payable->value,
        'amount' => '1000.00',
        'dueOn' => $today->addDays(5)->toDateString(),
        'visibility' => 'shared',
    ], 'MYR'));
    $obligation = $record->obligations->sole();

    $period = app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => $today->toDateString(),
        'endsOn' => $today->addDays(30)->toDateString(),
        'income' => '3000.00',
        'essentials' => '500.00',
        'reserve' => '100.00',
        'currency' => 'MYR',
    ]));
    app(AddBudgetIncome::class)->handle($user, $period, AddBudgetIncomeData::fromInput([
        'occurredOn' => $today->addDays(10)->toDateString(),
        'amount' => '3000.00',
        'label' => 'Salary',
    ], 'MYR'));

    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'budgetPeriod' => $period])
        ->assertSee(__('plans.recovery_title'))
        ->call('preparePauseProposal', (string) $obligation->getKey())
        ->assertSee(__('plans.proposal_prepared'));

    $proposal = RecordProposal::query()->sole();
    expect($proposal->kind)->toBe(ProposalKind::Pause)
        ->and($proposal->status)->toBe(ProposalStatus::Draft)
        ->and($proposal->obligation_id)->toBe($obligation->getKey())
        ->and($proposal->rationale)->toContain($today->addDays(5)->toDateString());
});

test('pause preparation is unavailable when the forecast is feasible', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $today = CarbonImmutable::today($profile->timezone);

    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Supplier',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'dueOn' => $today->addDays(5)->toDateString(),
        'visibility' => 'shared',
    ], 'MYR'));

    $period = app(CreateBudgetPeriod::class)->handle($user, $profile, CreateBudgetPeriodData::fromInput([
        'startsOn' => $today->toDateString(),
        'endsOn' => $today->addDays(30)->toDateString(),
        'income' => '3000.00',
        'essentials' => '100.00',
        'reserve' => '0',
        'currency' => 'MYR',
    ]));
    app(AddBudgetIncome::class)->handle($user, $period, AddBudgetIncomeData::fromInput([
        'occurredOn' => $today->toDateString(),
        'amount' => '3000.00',
        'label' => 'Salary',
    ], 'MYR'));

    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'budgetPeriod' => $period])
        ->call('preparePauseProposal', (string) $record->obligations->sole()->getKey())
        ->assertHasErrors(['proposal']);

    expect(RecordProposal::query()->count())->toBe(0);
});
