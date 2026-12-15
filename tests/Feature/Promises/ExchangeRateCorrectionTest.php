<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\SetExchangeRateData;
use App\Features\PromiseTracker\Actions\Profiles\SetExchangeRate;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Queries\ConvertedView;
use App\Features\PromiseTracker\Models\ExchangeRate;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

test('same-day exchange rate replacement preserves immutable before/after correction evidence', function (): void {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $today = today($profile->timezone)->toDateString();
    app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'FX correction counterparty',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));

    $save = fn (string $rate, string $source, ?string $ratedOn = null): ExchangeRate => app(SetExchangeRate::class)->handle($user, $profile, SetExchangeRateData::fromInput([
        'from' => 'MYR',
        'to' => 'USD',
        'rate' => $rate,
        'ratedOn' => $ratedOn ?? $today,
        'source' => $source,
    ]));

    $save('0.25', 'bank-a');
    $save('0.26', 'bank-b');

    expect(ExchangeRate::query()->where('profile_id', $profile->getKey())->count())->toBe(1)
        ->and(ExchangeRate::query()->sole()->source)->toBe('bank-b')
        ->and((string) ExchangeRate::query()->sole()->rate)->toBe('0.26000000');

    $entries = $profile->activityEntries()
        ->where('action', 'exchange_rate_saved')
        ->oldest('occurred_at')->oldest('id')->get();

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->before)->toBeNull()
        ->and($entries[0]->after)->toHaveCount(5)
        ->and($entries[0]->after)->toMatchArray([
            'from' => 'MYR',
            'to' => 'USD',
            'rate' => '0.25000000',
            'rated_on' => $today,
            'source' => 'bank-a',
        ])
        ->and($entries[1]->before)->toHaveCount(5)
        ->and($entries[1]->before)->toMatchArray([
            'from' => 'MYR',
            'to' => 'USD',
            'rate' => '0.25000000',
            'rated_on' => $today,
            'source' => 'bank-a',
        ])
        ->and($entries[1]->after)->toHaveCount(5)
        ->and($entries[1]->after)->toMatchArray([
            'from' => 'MYR',
            'to' => 'USD',
            'rate' => '0.26000000',
            'rated_on' => $today,
            'source' => 'bank-b',
        ]);

    $converted = app(ConvertedView::class)->forProfile($profile, 'USD', $user);

    expect($converted['to_pay']['sources']['MYR']['rate'])->toBe('0.26000000')
        ->and($converted['to_pay']['sources']['MYR']['source'])->toBe('bank-b')
        ->and($converted['to_pay']['sources']['MYR']['rated_on'])->toBe($today);
});

test('exchange rates for different days coexist and the latest rated day wins conversion', function (): void {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $today = today($profile->timezone);
    app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'FX history counterparty',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));

    $save = fn (string $rate, string $source, string $ratedOn): ExchangeRate => app(SetExchangeRate::class)->handle($user, $profile, SetExchangeRateData::fromInput([
        'from' => 'MYR',
        'to' => 'USD',
        'rate' => $rate,
        'ratedOn' => $ratedOn,
        'source' => $source,
    ]));

    $save('0.20', 'bank-old', $today->copy()->subDays(2)->toDateString());
    $save('0.30', 'bank-new', $today->copy()->subDays(1)->toDateString());

    expect(ExchangeRate::query()->where('profile_id', $profile->getKey())->count())->toBe(2);

    $converted = app(ConvertedView::class)->forProfile($profile, 'USD', $user);

    expect($converted['to_pay']['sources']['MYR']['rate'])->toBe('0.30000000')
        ->and($converted['to_pay']['sources']['MYR']['source'])->toBe('bank-new')
        ->and($converted['to_pay']['sources']['MYR']['rated_on'])->toBe($today->copy()->subDays(1)->toDateString())
        ->and($profile->activityEntries()->where('action', 'exchange_rate_saved')->count())->toBe(2);
});

test('exchange rate writes require profile update authorization and rejected writes leave no trace', function (): void {
    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    expect(fn () => app(SetExchangeRate::class)->handle($outsider, $profile, SetExchangeRateData::fromInput([
        'from' => 'MYR',
        'to' => 'USD',
        'rate' => '0.25',
        'ratedOn' => today($profile->timezone)->toDateString(),
        'source' => 'bank-a',
    ])))->toThrow(AuthorizationException::class)
        ->and(ExchangeRate::query()->count())->toBe(0)
        ->and($profile->activityEntries()->where('action', 'exchange_rate_saved')->count())->toBe(0);
});
