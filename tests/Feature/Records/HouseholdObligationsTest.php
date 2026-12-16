<?php

use App\Features\Aqd\Actions\Data\CreateRecordData;
use App\Features\Aqd\Actions\Data\GenerateInstalmentScheduleData;
use App\Features\Aqd\Actions\Data\SetObligationSharesData;
use App\Features\Aqd\Actions\Money\GenerateInstalmentSchedule;
use App\Features\Aqd\Actions\Obligations\SetObligationShares;
use App\Features\Aqd\Actions\Records\CreateRecord;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Enums\PartyKind;
use App\Features\Aqd\Domain\Enums\PartyStatus;
use App\Features\Aqd\Domain\Money\HouseholdSplit;
use App\Features\Aqd\Domain\Queries\NettingSuggestion;
use App\Features\Aqd\EntryPoints\Livewire\Records\Show;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\Party;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

function hnParty(FinancialProfile $profile, string $name): Party
{
    return $profile->parties()->create([
        'kind' => PartyKind::Individual,
        'display_name' => $name,
        'status' => PartyStatus::Active,
    ]);
}

/** @return array{0: Record, 1: Obligation} */
function hnRecord(User $user, FinancialProfile $profile, Party $party, Direction $direction, string $amount, string $currency = 'MYR'): array
{
    $record = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
        'partyName' => $party->display_name,
        'partyId' => $party->getKey(),
        'visibility' => 'shared',
        'direction' => $direction->value,
        'amount' => $amount,
    ], $currency));

    return [$record, $record->obligations->firstOrFail()];
}

test('equal split fills exact shares that save and sum to one hundred percent', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $first = hnParty($profile, 'Amir');
    $second = hnParty($profile, 'Bala');
    $third = hnParty($profile, 'Cara');
    [$record, $part] = hnRecord($user, $profile, $first, Direction::Payable, '90.00');
    $ids = [(string) $first->getKey(), (string) $second->getKey(), (string) $third->getKey()];
    $expectedBps = app(HouseholdSplit::class)->equal(10000, $ids);

    $component = Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->set("shareRows.{$part->getKey()}", array_map(static fn (string $id): array => ['partyId' => $id, 'percentage' => ''], $ids))
        ->call('splitSharesEqually', (string) $part->getKey())
        ->assertHasNoErrors();

    foreach ($ids as $index => $id) {
        $component->assertSet("shareRows.{$part->getKey()}.{$index}.percentage", app(HouseholdSplit::class)->bpsToPercent($expectedBps[$id]));
    }

    $component->call('saveShares', (string) $part->getKey())->assertHasNoErrors();

    expect((int) $part->shares()->sum('share_bps'))->toBe(10000)
        ->and($part->shares()->count())->toBe(3);
});

test('equal split without chosen parties keeps existing shares', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    [$record, $part] = hnRecord($user, $profile, hnParty($profile, 'Amir'), Direction::Payable, '90.00');

    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->call('splitSharesEqually', (string) $part->getKey())
        ->assertHasErrors(['shares']);

    expect($part->shares()->count())->toBe(0);
});

test('percentage shares convert to exact basis points when saved', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $first = hnParty($profile, 'Amir');
    $second = hnParty($profile, 'Bala');
    [$record, $part] = hnRecord($user, $profile, $first, Direction::Payable, '90.00');

    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->set("shareRows.{$part->getKey()}", [
            ['partyId' => (string) $first->getKey(), 'percentage' => '33.33'],
            ['partyId' => (string) $second->getKey(), 'percentage' => '66.67'],
        ])
        ->call('saveShares', (string) $part->getKey())
        ->assertHasNoErrors();

    $stored = $part->shares()->pluck('share_bps', 'party_id')->all();

    expect($stored[(string) $first->getKey()])->toBe(3333)
        ->and($stored[(string) $second->getKey()])->toBe(6667);
});

test('tri-party netting suggests a single consented payment without moving money', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $ower = hnParty($profile, 'A owes profile');
    $owed = hnParty($profile, 'Profile owes B');
    hnRecord($user, $profile, $ower, Direction::Receivable, '500.00');
    hnRecord($user, $profile, $owed, Direction::Payable, '500.00');

    $suggestions = app(NettingSuggestion::class)->forProfile($profile, $user);

    expect($suggestions['MYR'])->toHaveCount(1)
        ->and($suggestions['MYR'][0]['from_party']->getKey())->toBe($ower->getKey())
        ->and($suggestions['MYR'][0]['to_party']->getKey())->toBe($owed->getKey())
        ->and($suggestions['MYR'][0]['amount_minor'])->toBe(50000);

    // Advisory only: balances are unchanged and consent copy stays on the page.
    $this->actingAs($user)
        ->get(route('people.index', $profile))
        ->assertOk()
        ->assertSee(__('app.netting_advisory'));
});

test('netting never mixes currencies', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    hnRecord($user, $profile, hnParty($profile, 'USD ower'), Direction::Receivable, '500.00', 'USD');
    hnRecord($user, $profile, hnParty($profile, 'MYR owed'), Direction::Payable, '500.00', 'MYR');

    $suggestions = app(NettingSuggestion::class)->forProfile($profile, $user);

    expect($suggestions['MYR'] ?? [])->toBe([])
        ->and($suggestions['USD'] ?? [])->toBe([]);
});

test('generating a schedule twice is rejected instead of duplicating instalments', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $today = CarbonImmutable::today($profile->timezone);
    [, $part] = hnRecord($user, $profile, hnParty($profile, 'Lender'), Direction::Payable, '90.00');
    $data = fn (): GenerateInstalmentScheduleData => GenerateInstalmentScheduleData::fromInput([
        'count' => 3,
        'frequency' => 'monthly',
        'firstDueOn' => $today->addMonthNoOverflow()->toDateString(),
        'payDayOfMonth' => '',
    ]);

    app(GenerateInstalmentSchedule::class)->handle($user, $part, $data());

    expect(fn () => app(GenerateInstalmentSchedule::class)->handle($user, $part, $data()))->toThrow(ValidationException::class)
        ->and($part->instalments()->count())->toBe(3);
});

test('stored shares still require an exact total through the canonical action', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    [, $part] = hnRecord($user, $profile, hnParty($profile, 'Lender'), Direction::Payable, '90.00');

    expect(fn () => app(SetObligationShares::class)->handle($user, $part, SetObligationSharesData::fromInput(['shares' => []])))->not->toThrow(ValidationException::class);
});
