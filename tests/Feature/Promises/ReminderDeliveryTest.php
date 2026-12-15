<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\ScheduleReminderData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Profiles\RemoveMember;
use App\Features\PromiseTracker\Actions\Profiles\SetNotificationPreference;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Reminders\ScheduleReminder;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ReminderChannel;
use App\Features\PromiseTracker\Domain\Enums\ReminderStatus;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ReminderDue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

pest()->use(RefreshDatabase::class);

test('due delivery uses Laravel database notifications, expands recipients, and is idempotent', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);

    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Delivery target',
        'visibility' => 'shared',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'dueOn' => today()->addDay()->toDateString(),
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $reminder = app(ScheduleReminder::class)->handle($editor, $obligation, ScheduleReminderData::fromInput([
        'remindOn' => today()->toDateString(),
    ]));
    $before = app(OutstandingBalance::class)->forObligation($obligation->fresh());

    $this->artisan('reminders:send-due')->assertExitCode(0);
    $this->artisan('reminders:send-due')->assertExitCode(0);

    expect(Reminder::query()->whereKey($reminder->getKey())->firstOrFail()->status)->toBe(ReminderStatus::Sent)
        ->and(DB::table('notifications')->count())->toBe(2)
        ->and(app(OutstandingBalance::class)->forObligation($obligation->fresh()))->toBe($before);
    $this->assertDatabaseHas('notifications', [
        'type' => NotificationType::ReminderDue->value,
        'notifiable_id' => $owner->getKey(),
    ]);
    $this->assertDatabaseHas('notifications', [
        'type' => NotificationType::ReminderDue->value,
        'notifiable_id' => $editor->getKey(),
    ]);
    $this->assertDatabaseMissing('notifications', ['notifiable_id' => $viewer->getKey()]);

    $payload = $owner->fresh()->notifications()->firstOrFail()->data;
    expect($payload)->toMatchArray([
        'reminder_id' => $reminder->getKey(),
        'profile_id' => $profile->getKey(),
        'title' => $record->title,
        'positions_snapshot' => ['MYR' => ['amount_minor' => 1000, 'direction' => Direction::Payable->value]],
        'direction_snapshot' => null,
        'due_on_snapshot' => $obligation->due_on->toDateString(),
    ]);
});

test('the reminder creator is included when still an editor member and recipient ids are deduplicated', function () {
    $owner = User::factory()->create();
    $creator = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $creator->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Creator covered',
        'visibility' => 'shared',
        'direction' => Direction::Receivable->value,
        'amount' => '5.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $reminder = Reminder::query()->create([
        'obligation_id' => $obligation->getKey(),
        'remind_on' => today(),
        'channel' => ReminderChannel::Database,
        'status' => ReminderStatus::Pending,
        'created_by' => $creator->getKey(),
    ]);

    $this->artisan('reminders:send-due')->assertExitCode(0);

    expect($creator->fresh()->notifications()->count())->toBe(1)
        ->and($owner->fresh()->notifications()->count())->toBe(1)
        ->and(Reminder::query()->whereKey($reminder->getKey())->firstOrFail()->status->value)->toBe(ReminderStatus::Sent->value);
});

test('due evaluation uses each profile timezone across a midnight boundary', function () {
    $tokyoUser = User::factory()->create();
    $losAngelesUser = User::factory()->create();
    $tokyoProfile = $tokyoUser->financialProfiles()->firstOrFail();
    $losAngelesProfile = $losAngelesUser->financialProfiles()->firstOrFail();
    $tokyoProfile->forceFill(['timezone' => 'Asia/Tokyo'])->save();
    $losAngelesProfile->forceFill(['timezone' => 'America/Los_Angeles'])->save();

    $tokyoRecord = app(CreatePromise::class)->handle($tokyoUser, $tokyoProfile, CreatePromiseData::fromInput([
        'partyName' => 'Tokyo midnight',
        'direction' => Direction::Payable->value,
        'amount' => '1.00',
    ], 'MYR'));
    $losAngelesRecord = app(CreatePromise::class)->handle($losAngelesUser, $losAngelesProfile, CreatePromiseData::fromInput([
        'partyName' => 'Los Angeles midnight',
        'direction' => Direction::Payable->value,
        'amount' => '1.00',
    ], 'MYR'));
    $tokyoReminder = Reminder::query()->create([
        'obligation_id' => $tokyoRecord->obligations->firstOrFail()->getKey(),
        'remind_on' => '2026-01-02',
        'channel' => ReminderChannel::Database,
        'status' => ReminderStatus::Pending,
        'created_by' => $tokyoUser->getKey(),
    ]);
    $losAngelesReminder = Reminder::query()->create([
        'obligation_id' => $losAngelesRecord->obligations->firstOrFail()->getKey(),
        'remind_on' => '2026-01-01',
        'channel' => ReminderChannel::Database,
        'status' => ReminderStatus::Pending,
        'created_by' => $losAngelesUser->getKey(),
    ]);

    $this->travelTo(Carbon::create(2026, 1, 1, 16, 30, 0, 'UTC'));
    $this->artisan('reminders:send-due')->assertExitCode(0);

    expect(Reminder::query()->whereKey($tokyoReminder->getKey())->firstOrFail()->status->value)->toBe(ReminderStatus::Sent->value)
        ->and(Reminder::query()->whereKey($losAngelesReminder->getKey())->firstOrFail()->status->value)->toBe(ReminderStatus::Sent->value);
});

test('disabled reminder preference suppresses only delivery and re-enabling restores the next delivery', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    app(SetNotificationPreference::class)->handle($user, NotificationType::ReminderDue, false);
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Preference target',
        'direction' => Direction::Payable->value,
        'amount' => '2.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $first = Reminder::query()->create([
        'obligation_id' => $obligation->getKey(),
        'remind_on' => today(),
        'channel' => ReminderChannel::Database,
        'status' => ReminderStatus::Pending,
        'created_by' => $user->getKey(),
    ]);

    $this->artisan('reminders:send-due')->assertExitCode(0);

    expect(Reminder::query()->whereKey($first->getKey())->firstOrFail()->status->value)->toBe(ReminderStatus::Sent->value)
        ->and($user->fresh()->notifications()->count())->toBe(0);

    app(SetNotificationPreference::class)->handle($user, NotificationType::ReminderDue, true);
    $second = Reminder::query()->create([
        'obligation_id' => $obligation->getKey(),
        'remind_on' => today(),
        'channel' => ReminderChannel::Database,
        'status' => ReminderStatus::Pending,
        'created_by' => $user->getKey(),
    ]);

    $this->artisan('reminders:send-due')->assertExitCode(0);

    expect(Reminder::query()->whereKey($second->getKey())->firstOrFail()->status->value)->toBe(ReminderStatus::Sent->value)
        ->and($user->fresh()->notifications()->count())->toBe(1);
});

test('reminder email never includes financial details or a record-specific link', function (string $locale) {
    app()->setLocale($locale);
    $notification = new ReminderDue([
        'title' => 'Confidential counterparty',
        'positions_snapshot' => ['MYR' => ['amount_minor' => 123456, 'direction' => Direction::Payable->value]],
        'due_on_snapshot' => '2026-10-23',
        'action_url' => 'https://example.com/private-record',
    ], ReminderChannel::Mail);

    $mail = $notification->toMail(User::factory()->make());
    expect($mail->subject)->toBe(__('app.reminder_email_subject'))
        ->and($mail->introLines)->toBe([__('app.reminder_email_body')])
        ->and($mail->actionUrl)->toBe(route('home'))
        ->and($mail->actionText)->toBe(__('app.reminder_email_action'));
})->with(['en', 'ms']);

test('private reminders remain pending during departure and deliver only to their creator after rejoining', function () {
    $owner = User::factory()->create();
    $creator = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $creator->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $record = app(CreatePromise::class)->handle($creator, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Private reminder',
        'visibility' => 'private',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $reminder = app(ScheduleReminder::class)->handle($creator, $record->obligations->firstOrFail(), ScheduleReminderData::fromInput([
        'remindOn' => today()->toDateString(),
    ]));

    app(RemoveMember::class)->handle($owner, $member);
    $this->artisan('reminders:send-due')->assertExitCode(0);

    expect($reminder->fresh()->status)->toBe(ReminderStatus::Pending)
        ->and($owner->notifications()->count())->toBe(0)
        ->and($creator->notifications()->count())->toBe(0);

    $member->refresh()->forceFill(['revoked_at' => null])->save();
    $this->artisan('reminders:send-due')->assertExitCode(0);

    expect($reminder->fresh()->status)->toBe(ReminderStatus::Sent)
        ->and($owner->notifications()->count())->toBe(0)
        ->and($creator->notifications()->count())->toBe(1);
});

test('archived records do not deliver reminders and restored records use effective money directions', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Effective balance',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $date = today($profile->timezone)->toDateString();
    app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::confirmed(1500, 'MYR', MoneyEntry::Payment, $date, allowOverpayment: true));
    $reminder = app(ScheduleReminder::class)->handle($user, $obligation->fresh(), ScheduleReminderData::fromInput([
        'remindOn' => $date,
    ]));

    $record->forceFill(['is_archived' => true])->save();
    $this->artisan('reminders:send-due')->assertExitCode(0);
    expect($reminder->fresh()->status)->toBe(ReminderStatus::Pending)
        ->and($user->notifications()->count())->toBe(0);

    $record->forceFill(['is_archived' => false])->save();
    $this->artisan('reminders:send-due')->assertExitCode(0);
    expect($reminder->fresh()->status)->toBe(ReminderStatus::Sent)
        ->and($user->notifications()->firstOrFail()->data)->toMatchArray([
            'positions_snapshot' => ['MYR' => ['amount_minor' => 500, 'direction' => Direction::Receivable->value]],
            'direction_snapshot' => null,
        ]);
});
