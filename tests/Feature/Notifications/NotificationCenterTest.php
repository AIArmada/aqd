<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\ReminderChannel;
use App\Features\PromiseTracker\Domain\Enums\ReminderStatus;
use App\Features\PromiseTracker\EntryPoints\Livewire\Notifications\NotificationCenter;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ReminderDue;
use Filament\Notifications\Livewire\Notifications as FilamentNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

/** @return array{record:Record, reminder:Reminder, notification:DatabaseNotification} */
$makeReminderNotification = function (User $user, string $title = 'Inbox reminder'): array {
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Inbox person',
        'direction' => Direction::Payable->value,
        'amount' => '12.34',
        'dueOn' => '2026-09-10',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $reminder = Reminder::query()->create([
        'obligation_id' => $obligation->getKey(),
        'remind_on' => '2026-09-07',
        'channel' => ReminderChannel::Database,
        'status' => ReminderStatus::Sent,
        'created_by' => $user->getKey(),
    ]);
    $user->notify(new ReminderDue([
        'reminder_id' => $reminder->getKey(),
        'profile_id' => $profile->getKey(),
        'profile_name' => $profile->name,
        'record_id' => $record->getKey(),
        'title' => $title,
        'positions_snapshot' => ['MYR' => ['amount_minor' => 1234, 'direction' => Direction::Payable->value]],
        'direction_snapshot' => null,
        'due_on_snapshot' => '2026-09-10',
    ]));

    return [
        'record' => $record,
        'reminder' => $reminder,
        'notification' => $user->notifications()->where('data', 'like', '%'.$title.'%')->firstOrFail(),
    ];
};

test('the layout bell shows the signed-in user unread count', function () use ($makeReminderNotification) {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $makeReminderNotification($user);

    $read = $makeReminderNotification($user, 'Already read');
    $read['notification']->markAsRead();

    $this->actingAs($user)
        ->get(route('promises.index', $profile))
        ->assertOk()
        ->assertSee('notification-bell')
        ->assertSee('1 unread notifications');
});

test('the inbox is global, shows snapshot context, and isolates users', function () use ($makeReminderNotification) {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $mine = $makeReminderNotification($user, 'My promise reminder');
    $makeReminderNotification($otherUser, 'Private other reminder');

    $this->actingAs($user)->get(route('notifications.index'))->assertOk()->assertSee('My promise reminder')->assertDontSee('Private other reminder')->assertSee('RM12.34')->assertSee('Due 10 Sep 2026');

    $this->actingAs($user);
    Livewire::test(NotificationCenter::class)
        ->assertSee('My promise reminder')
        ->assertDontSee('Private other reminder');
    expect($mine['notification']->fresh()->read_at)->toBeNull();
});

test('the app inbox keeps its component identity and Filament keeps the notifications alias', function () {
    $user = User::factory()->create();
    $component = Livewire::actingAs($user)->test(NotificationCenter::class);

    expect($component->instance())->toBeInstanceOf(NotificationCenter::class)
        ->and(Livewire::new('notifications'))->toBeInstanceOf(FilamentNotifications::class);
});

test('single and all mark-read actions use the official read_at column', function () use ($makeReminderNotification) {
    $user = User::factory()->create();
    $first = $makeReminderNotification($user, 'First reminder');
    $second = $makeReminderNotification($user, 'Second reminder');

    $this->actingAs($user);
    Livewire::test(NotificationCenter::class)
        ->call('markRead', $first['notification']->getKey());

    expect($first['notification']->fresh()->read_at)->not->toBeNull()
        ->and($second['notification']->fresh()->read_at)->toBeNull();

    $this->actingAs($user);
    Livewire::test(NotificationCenter::class)
        ->call('markAllRead');

    expect($second['notification']->fresh()->read_at)->not->toBeNull();
});

test('inbox dismiss and snooze reuse reminder actions', function () use ($makeReminderNotification) {
    $user = User::factory()->create();
    $dismissed = $makeReminderNotification($user, 'Dismiss me');
    $this->actingAs($user);
    Livewire::test(NotificationCenter::class)
        ->call('dismiss', $dismissed['notification']->getKey());
    expect($dismissed['reminder']->fresh()->status)->toBe(ReminderStatus::Dismissed)
        ->and($dismissed['notification']->fresh()->read_at)->not->toBeNull();

    $snoozed = $makeReminderNotification($user, 'Snooze me');
    Livewire::actingAs($user)->test(NotificationCenter::class)
        ->call('snooze', $snoozed['notification']->getKey());
    expect($snoozed['reminder']->fresh()->status)->toBe(ReminderStatus::Snoozed)
        ->and($snoozed['reminder']->fresh()->snoozed_until->toDateString())->toBe(today($user->financialProfiles()->firstOrFail()->timezone)->addDay()->toDateString())
        ->and($snoozed['notification']->fresh()->read_at)->not->toBeNull();
});

test('notification inbox only accepts the current user notification ids', function () use ($makeReminderNotification) {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $other = $makeReminderNotification($otherUser, 'Other user reminder');

    $this->actingAs($user);
    Livewire::test(NotificationCenter::class)
        ->call('markRead', $other['notification']->getKey())
        ->assertNotFound();

    expect($other['notification']->fresh()->read_at)->toBeNull();
});

test('inbox batches record visibility and rejects mismatched profile snapshots', function () use ($makeReminderNotification) {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $makeReminderNotification($user, 'Visible first');
    $makeReminderNotification($user, 'Visible second');
    $hidden = $makeReminderNotification($user, 'Mismatched profile');
    $hidden['notification']->update(['data' => array_replace($hidden['notification']->data, [
        'profile_id' => $other->financialProfiles()->firstOrFail()->getKey(),
    ])]);
    $invalid = $makeReminderNotification($user, 'Invalid record');
    $invalid['notification']->update(['data' => array_replace($invalid['notification']->data, ['record_id' => 'invalid'])]);
    $this->actingAs($user);

    $component = new NotificationCenter;
    $rows = $component->render()->getData()['notifications'];

    expect($rows->pluck('title')->all())->toContain('Visible first', 'Visible second')
        ->not->toContain('Mismatched profile', 'Invalid record');
});

test('malformed notification snapshots cannot open or mutate a different record', function () use ($makeReminderNotification) {
    $user = User::factory()->create();
    $first = $makeReminderNotification($user, 'First snapshot');
    $second = $makeReminderNotification($user, 'Second snapshot');
    $first['notification']->update(['data' => array_replace($first['notification']->data, [
        'record_id' => $second['record']->getKey(),
    ])]);
    Livewire::actingAs($user)->test(NotificationCenter::class)
        ->call('dismiss', $first['notification']->getKey())
        ->assertNotFound();
    expect($first['reminder']->fresh()->status)->toBe(ReminderStatus::Sent);

    $first['notification']->update(['data' => array_replace($first['notification']->data, ['record_id' => ['invalid']])]);
    Livewire::actingAs($user)->test(NotificationCenter::class)
        ->call('openPromise', $first['notification']->getKey())
        ->assertNotFound();
    expect($first['notification']->fresh()->read_at)->toBeNull();
});

test('the unread badge and mark-read actions exclude notifications that have lost current disclosure', function () use ($makeReminderNotification) {
    $user = User::factory()->create();
    $owner = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $otherProfile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $otherProfile->getKey(), 'user_id' => $user->getKey(),
        'role' => MemberRole::Editor, 'accepted_at' => now(),
    ]);
    $shared = Record::factory()->create([
        'profile_id' => $otherProfile->getKey(), 'created_by' => $owner->getKey(),
        'visibility' => RecordVisibility::Shared,
    ]);
    $visible = $makeReminderNotification($user, 'Still visible');
    $user->notify(new ReminderDue([
        'profile_id' => $otherProfile->getKey(), 'record_id' => $shared->getKey(),
        'title' => 'Former shared title',
    ]));
    $notification = $user->notifications()->where('data', 'like', '%Former shared title%')->firstOrFail();

    $this->actingAs($user)->get(route('promises.index', $profile))->assertOk()->assertSee('2 unread notifications');
    $shared->forceFill(['visibility' => RecordVisibility::Private])->save();

    $this->get(route('promises.index', $profile))->assertOk()->assertSee('1 unread notifications')->assertDontSee('2 unread notifications');
    $this->get(route('notifications.index'))->assertOk()->assertDontSee('Former shared title');
    Livewire::actingAs($user)->test(NotificationCenter::class)->call('markRead', $notification->getKey())->assertNotFound();
    Livewire::actingAs($user)->test(NotificationCenter::class)->call('markAllRead')->assertHasNoErrors();
    expect($visible['notification']->fresh()->read_at)->not->toBeNull()
        ->and($notification->fresh()->read_at)->toBeNull();
});
