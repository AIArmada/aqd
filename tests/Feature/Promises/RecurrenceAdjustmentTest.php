<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Obligations\GenerateOccurrences;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\DueAdjustment;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

test('weekend due adjustments roll saturday occurrences deterministically', function (string $adjustment, array $expected): void {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Weekend Tenant',
        'amount' => '500.00',
        'direction' => Direction::Receivable->value,
        'kind' => ObligationKind::Recurring->value,
        'recurrenceFrequency' => 'monthly',
        'recurrenceInterval' => 1,
        'recurrenceDueAdjustment' => $adjustment,
        'recurrenceAmount' => '500.00',
        'recurrenceStartOn' => '2026-01-31',
        'recurrenceEndOn' => '2026-03-31',
    ], 'MYR'));
    $parent = $record->obligations()->sole();

    expect($parent->recurrence->due_adjustment)->toBe(DueAdjustment::from($adjustment));

    $created = app(GenerateOccurrences::class)->handle($user, $parent);

    expect($created)->toHaveCount(3)
        ->and(array_map(static fn ($occurrence): string => $occurrence->due_on->toDateString(), $created))->toBe($expected);
})->with([
    'none keeps weekend dates' => ['none', ['2026-01-31', '2026-02-28', '2026-03-31']],
    'following moves to monday' => ['following', ['2026-02-02', '2026-03-02', '2026-03-31']],
    'preceding moves to friday' => ['preceding', ['2026-01-30', '2026-02-27', '2026-03-31']],
    'modified following stays in month' => ['modified_following', ['2026-01-30', '2026-02-27', '2026-03-31']],
]);
