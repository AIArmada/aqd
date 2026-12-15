<?php

use App\Features\PromiseTracker\Actions\Data\AcknowledgeShareData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\AcknowledgeShare;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Domain\Queries\Entitlements;
use App\Features\PromiseTracker\Domain\Queries\ProductMetrics;
use App\Features\PromiseTracker\Models\ProfileEntitlement;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

pest()->use(RefreshDatabase::class);

test('second-country fixture runs the core flow with zero-decimal currency and a foreign timezone', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $profile->forceFill(['timezone' => 'Pacific/Auckland', 'base_currency' => 'JPY', 'country_code' => 'NZ'])->save();

    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Aroha MacLeod',
        'direction' => Direction::Receivable->value,
        'amount' => '1500',
        'dueOn' => today('Pacific/Auckland')->addDays(14)->toDateString(),
    ], 'JPY'));
    $obligation = $record->obligations()->sole();

    expect($obligation->moneySubject->currency)->toBe('JPY')
        ->and($obligation->moneyMovements()->where('amount_minor', 1500)->exists())->toBeTrue()
        ->and(Money::parseMajor('1500', 'JPY')->amountMinor)->toBe(1500);

    expect(fn () => Money::parseMajor('1500.50', 'JPY'))->toThrow(InvalidArgumentException::class);

    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]))['share'];
    $hash = app(AgreementSnapshot::class)->hash(app(AgreementSnapshot::class)->forRecord($record));
    app(AcknowledgeShare::class)->handle($share, AcknowledgeShareData::fromInput([
        'name' => 'Aroha MacLeod',
        'agreementHash' => $hash,
    ]));
    expect($share->fresh()->acknowledged_name)->toBe('Aroha MacLeod');

    $party = $record->counterparties()->firstOrFail();
    $response = $this->actingAs($owner)->get(route('people.statement.pdf', ['profile' => $profile, 'party' => $party]));
    $response->assertOk();
    $content = (string) $response->getContent();
    expect($content)->toStartWith('%PDF')
        ->and($content)->toContain('Aroha MacLeod');
});

test('entitlements resolve without a billing provider and never lock out records or exports', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    expect(app(Entitlements::class)->effectiveTier($profile))->toBe(EntitlementTier::Free);

    ProfileEntitlement::query()->create([
        'financial_profile_id' => $profile->getKey(),
        'tier' => EntitlementTier::Plus,
        'status' => EntitlementStatus::Expired,
        'current_period_ends_at' => now()->subDay(),
    ]);
    expect(app(Entitlements::class)->effectiveTier($profile))->toBe(EntitlementTier::Free)
        ->and(app(Entitlements::class)->forProfile($profile)['paid'])->toBeFalse();

    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Lockout Check',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));

    $this->actingAs($owner)->get(route('profile.exports.csv', ['profile' => $profile]))->assertOk()->assertSee('Lockout Check', false);

    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]))['share'];
    $hash = app(AgreementSnapshot::class)->hash(app(AgreementSnapshot::class)->forRecord($record));
    app(AcknowledgeShare::class)->handle($share, AcknowledgeShareData::fromInput([
        'name' => 'Lockout Check',
        'agreementHash' => $hash,
    ]));
    expect($share->fresh()->acknowledged_at)->not->toBeNull();
});

test('operator command sets entitlements idempotently and rejects unknown tiers', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    Artisan::call('promise:set-entitlement', [
        'profile' => $profile->getKey(),
        'tier' => 'family',
        '--until' => now()->addDays(30)->toIso8601String(),
        '--reference' => 'manual-review-1',
    ]);
    Artisan::call('promise:set-entitlement', [
        'profile' => $profile->getKey(),
        'tier' => 'family',
        '--until' => now()->addDays(30)->toIso8601String(),
        '--reference' => 'manual-review-1',
    ]);

    expect(ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->count())->toBe(1)
        ->and(app(Entitlements::class)->effectiveTier($profile))->toBe(EntitlementTier::Family)
        ->and($profile->activityEntries()->where('action', 'profile_entitlement_set')->count())->toBe(2);

    expect(fn () => Artisan::call('promise:set-entitlement', [
        'profile' => $profile->getKey(),
        'tier' => 'enterprise',
    ]))->toThrow(InvalidArgumentException::class);
});

test('product metrics expose counts only without amounts or titles', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Metric Counterparty',
        'direction' => Direction::Payable->value,
        'amount' => '42.00',
    ], 'MYR'));

    $metrics = app(ProductMetrics::class)->forProfile($profile, $owner);
    $encoded = json_encode($metrics, JSON_THROW_ON_ERROR);

    expect($metrics['records'])->toBe(1)
        ->and($metrics['obligations_open'])->toBe(1)
        ->and($encoded)->not->toContain('Metric Counterparty')
        ->and($encoded)->not->toContain('42')
        ->and($encoded)->not->toContain($record->getKey());
});

test('settings show the transparent plan including legacy tier and counts-only metrics', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Settings Counterparty',
        'direction' => Direction::Payable->value,
        'amount' => '42.00',
    ], 'MYR'));

    Artisan::call('promise:set-entitlement', [
        'profile' => $profile->getKey(),
        'tier' => 'legacy',
        '--status' => 'active',
        '--until' => now()->addDays(30)->toIso8601String(),
    ]);

    expect(app(Entitlements::class)->effectiveTier($profile))->toBe(EntitlementTier::Legacy)
        ->and(EntitlementTier::Legacy->isPaid())->toBeTrue();

    $this->actingAs($owner)
        ->get(route('profile-settings.edit', ['profile' => $profile]))
        ->assertOk()
        ->assertSee('Legacy')
        ->assertSee('keep working on every plan')
        ->assertSee('not yet available for purchase')
        ->assertSee('Open obligations')
        ->assertDontSee('Settings Counterparty');
});
