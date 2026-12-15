<?php

use AIArmada\CommerceSupport\Features\UserPreferences\Api\NotificationChannel;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\ScheduleReminderData;
use App\Features\PromiseTracker\Actions\Profiles\SetNotificationPreference;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Reminders\ScheduleReminder;
use App\Features\PromiseTracker\Domain\Communication\QuietHours;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ReminderStatus;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\RecordShareNotificationRecipients;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

test('quiet window contains times including across midnight', function () {
    expect(QuietHours::contains('22:00', '07:00', '22:00'))->toBeTrue()
        ->and(QuietHours::contains('22:00', '07:00', '23:59'))->toBeTrue()
        ->and(QuietHours::contains('22:00', '07:00', '00:00'))->toBeTrue()
        ->and(QuietHours::contains('22:00', '07:00', '06:59'))->toBeTrue()
        ->and(QuietHours::contains('22:00', '07:00', '07:00'))->toBeFalse()
        ->and(QuietHours::contains('22:00', '07:00', '12:00'))->toBeFalse()
        ->and(QuietHours::contains('13:00', '14:00', '13:30'))->toBeTrue()
        ->and(QuietHours::contains('13:00', '14:00', '14:00'))->toBeFalse();

    $now = CarbonImmutable::create(2026, 1, 1, 23, 30, 0, 'UTC');
    expect(QuietHours::endsAt('22:00', '07:00', $now)->toDateTimeString())->toBe('2026-01-02 07:00:00')
        ->and(QuietHours::endsAt('13:00', '14:00', CarbonImmutable::create(2026, 1, 1, 13, 30, 0, 'UTC'))->toDateTimeString())->toBe('2026-01-01 14:00:00');
});

test('quiet hours persist per user, validate bounds and survive toggles', function () {
    $user = User::factory()->create();
    $preferences = app(SetNotificationPreference::class);
    $now = CarbonImmutable::create(2026, 1, 1, 23, 30, 0, 'UTC');

    expect(fn () => $preferences->setQuietHours($user, '22:00', null))->toThrow(ValidationException::class)
        ->and(fn () => $preferences->setQuietHours($user, '22:00', '22:00'))->toThrow(ValidationException::class)
        ->and(fn () => $preferences->setQuietHours($user, '9pm', '07:00'))->toThrow(ValidationException::class);

    $preferences->setQuietHours($user, '22:00', '07:00');

    expect($preferences->quietHours($user))->toBe(['start' => '22:00', 'end' => '07:00'])
        ->and($preferences->isQuietNow($user, NotificationType::ReminderDue, NotificationChannel::InApp, $now))->toBeTrue()
        ->and($preferences->isQuietNow($user, NotificationType::ReminderDue, NotificationChannel::InApp, $now->setTime(12, 0)))->toBeFalse()
        ->and($preferences->isQuietNow($user, NotificationType::ShareAcknowledged, NotificationChannel::InApp, $now))->toBeTrue();

    $preferences->handle($user, NotificationType::ReminderDue, false);

    expect($preferences->quietHours($user))->toBe(['start' => '22:00', 'end' => '07:00'])
        ->and($preferences->isEnabled($user, NotificationType::ReminderDue))->toBeFalse();

    $preferences->setQuietHours($user, null, null);

    expect($preferences->quietHours($user))->toBeNull()
        ->and($preferences->isQuietNow($user, NotificationType::ReminderDue, NotificationChannel::InApp, $now))->toBeFalse()
        ->and($preferences->isEnabled($user, NotificationType::ReminderDue))->toBe(false);
});

test('due reminders are held during quiet hours and sent after the window', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $profile->forceFill(['timezone' => 'UTC'])->save();

    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Quiet target',
        'visibility' => 'shared',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'dueOn' => '2026-01-03',
    ], 'MYR'));
    $reminder = app(ScheduleReminder::class)->handle($owner, $record->obligations->firstOrFail(), ScheduleReminderData::fromInput([
        'remindOn' => '2026-01-01',
    ]));
    app(SetNotificationPreference::class)->setQuietHours($owner, '22:00', '07:00');

    $this->travelTo(Carbon::create(2026, 1, 1, 23, 30, 0, 'UTC'));
    $this->artisan('reminders:send-due')->assertExitCode(0);

    $held = Reminder::query()->whereKey($reminder->getKey())->firstOrFail();
    expect($held->status)->toBe(ReminderStatus::Snoozed)
        ->and($held->snoozed_until?->toDateString())->toBe('2026-01-02')
        ->and(DB::table('notifications')->count())->toBe(0);

    $this->travelTo(Carbon::create(2026, 1, 2, 8, 0, 0, 'UTC'));
    $this->artisan('reminders:send-due')->assertExitCode(0);

    expect(Reminder::query()->whereKey($reminder->getKey())->firstOrFail()->status)->toBe(ReminderStatus::Sent)
        ->and(DB::table('notifications')->count())->toBe(1);
});

test('share notification recipients are filtered during quiet hours', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $profile->forceFill(['timezone' => 'UTC'])->save();

    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Quiet share',
        'visibility' => 'shared',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));

    app(SetNotificationPreference::class)->setQuietHours($owner, '22:00', '07:00');
    $recipients = app(RecordShareNotificationRecipients::class);

    $this->travelTo(Carbon::create(2026, 1, 1, 12, 0, 0, 'UTC'));
    expect($recipients->forRecord($record, NotificationType::ShareAcknowledged)->pluck('id')->all())->toContain((string) $owner->getKey());

    $this->travelTo(Carbon::create(2026, 1, 1, 23, 0, 0, 'UTC'));
    expect($recipients->forRecord($record, NotificationType::ShareAcknowledged)->pluck('id')->all())->not->toContain((string) $owner->getKey());
});
