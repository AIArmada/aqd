<?php

use App\Features\PromiseTracker\Actions\Profiles\SetNotificationPreference;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('notification settings toggle native category and channel preferences without touching other users', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    app(SetNotificationPreference::class)->handle($other, NotificationType::ReminderDue, false);
    $this->actingAs($user);

    $component = Livewire::test('pages::settings.profile')
        ->assertSet('reminderNotificationsEnabled', true)
        ->assertSet('shareAcknowledgedNotificationsEnabled', true)
        ->assertSet('shareDisputedNotificationsEnabled', true);

    expect($user->notificationPreferences()->count())->toBe(0);

    $component->set('reminderNotificationsEnabled', false)
        ->set('shareAcknowledgedNotificationsEnabled', false)
        ->set('shareDisputedNotificationsEnabled', false)
        ->set('proposalNotificationsEnabled', false)
        ->set('sharePaymentReportedNotificationsEnabled', false);

    foreach (NotificationType::cases() as $type) {
        foreach ($type->channels() as $channel) {
            $this->assertDatabaseHas('notification_preferences', [
                'user_type' => $user->getMorphClass(),
                'user_id' => $user->getKey(),
                'category' => $type->value,
                'channel' => $channel->value,
                'is_enabled' => false,
            ]);
        }
    }

    Livewire::test('pages::settings.profile')
        ->assertSet('reminderNotificationsEnabled', false)
        ->set('reminderNotificationsEnabled', true)
        ->set('shareAcknowledgedNotificationsEnabled', true)
        ->set('shareDisputedNotificationsEnabled', true);

    expect($user->notificationPreferences()->count())->toBe(10)
        ->and($user->notificationPreferences()->where('is_enabled', true)->count())->toBe(4)
        ->and($other->notificationPreferences()->where('is_enabled', false)->count())->toBe(2);
});
