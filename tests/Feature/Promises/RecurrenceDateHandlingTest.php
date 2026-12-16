<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Obligations\GenerateOccurrences;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\DueAdjustment;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\RecurrenceFrequency;
use App\Features\PromiseTracker\Domain\Queries\RecurrenceSchedule;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationRecurrence;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

function rdRule(array $overrides = []): ObligationRecurrence
{
    return ObligationRecurrence::factory()->make(array_merge([
        'frequency' => RecurrenceFrequency::Monthly,
        'interval_count' => 1,
        'due_adjustment' => DueAdjustment::None,
        'start_on' => '2026-01-15',
        'end_on' => null,
    ], $overrides));
}

test('date-only recurrence starts keep their calendar day in negative and positive extreme timezones', function () {
    $schedule = app(RecurrenceSchedule::class);
    $rule = rdRule();

    expect($schedule->dueOn($rule, 1, 'Pacific/Niue')->toDateString())->toBe('2026-01-15')
        ->and($schedule->dueOn($rule, 1, 'America/New_York')->toDateString())->toBe('2026-01-15')
        ->and($schedule->dueOn($rule, 1, 'Pacific/Kiritimati')->toDateString())->toBe('2026-01-15')
        ->and($schedule->dueOn($rule, 2, 'Pacific/Niue')->toDateString())->toBe('2026-02-15');
});

test('exact end_on date is included in negative timezones', function () {
    $schedule = app(RecurrenceSchedule::class);
    $rule = rdRule(['end_on' => '2026-02-15']);

    $occurrences = $schedule->occurrences($rule, '2026-12-31', 0, [], 'Pacific/Niue');

    expect(array_column($occurrences, 'due_on'))->toBe(['2026-01-15', '2026-02-15']);
});

test('weekend adjustment applies to the local calendar date in extreme timezones', function () {
    $schedule = app(RecurrenceSchedule::class);
    $following = rdRule([
        'frequency' => RecurrenceFrequency::Weekly,
        'start_on' => '2026-01-17',
        'due_adjustment' => DueAdjustment::Following,
    ]);
    $preceding = rdRule([
        'frequency' => RecurrenceFrequency::Weekly,
        'start_on' => '2026-01-17',
        'due_adjustment' => DueAdjustment::Preceding,
    ]);

    expect($schedule->dueOn($following, 1, 'Pacific/Niue')->toDateString())->toBe('2026-01-19')
        ->and($schedule->dueOn($preceding, 1, 'Pacific/Niue')->toDateString())->toBe('2026-01-16')
        ->and($schedule->dueOn($following, 1, 'Pacific/Kiritimati')->toDateString())->toBe('2026-01-19');
});

/** @return array{0: Record, 1: Obligation} */
function rdRecurring(User $user, string $timezone, string $startOn, string $endOn): array
{
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['timezone' => $timezone])->save();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Date landlord',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'kind' => ObligationKind::Recurring->value,
        'recurrenceFrequency' => 'weekly',
        'recurrenceInterval' => 1,
        'recurrenceAmount' => '100.00',
        'recurrenceStartOn' => $startOn,
        'recurrenceEndOn' => $endOn,
        'recurrenceDueAdjustment' => DueAdjustment::Following->value,
    ], 'MYR'));

    return [$record, $record->obligations->firstOrFail()];
}

test('manual and system generation agree on local dates and the exact end date in a negative timezone', function () {
    $manualUser = User::factory()->create();
    [, $manualParent] = rdRecurring($manualUser, 'Pacific/Niue', '2026-01-17', '2026-02-14');
    $systemUser = User::factory()->create();
    [, $systemParent] = rdRecurring($systemUser, 'Pacific/Niue', '2026-01-17', '2026-02-14');

    $manual = app(GenerateOccurrences::class)->handle($manualUser, $manualParent);
    $system = app(GenerateOccurrences::class)->handleSystem($systemParent);

    $expected = ['2026-01-19', '2026-01-26', '2026-02-02', '2026-02-09'];
    expect(array_map(static fn (Obligation $occurrence): string => $occurrence->due_on->toDateString(), $manual))->toBe($expected)
        ->and(array_map(static fn (Obligation $occurrence): string => $occurrence->due_on->toDateString(), $system))->toBe($expected);
});
