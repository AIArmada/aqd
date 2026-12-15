<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Notifications;

use App\Features\PromiseTracker\Actions\Data\SnoozeReminderData;
use App\Features\PromiseTracker\Actions\Notifications\MarkNotificationsRead;
use App\Features\PromiseTracker\Actions\Reminders\DismissReminder;
use App\Features\PromiseTracker\Actions\Reminders\SnoozeReminder;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Money\Currency;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\NotificationVisibilityQuery;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Component;

final class NotificationCenter extends Component
{
    public function markRead(string $notificationId, MarkNotificationsRead $markNotificationsRead): void
    {
        $markNotificationsRead->one($this->user(), $this->notificationForUser($notificationId));
    }

    public function markAllRead(MarkNotificationsRead $markNotificationsRead): void
    {
        $markNotificationsRead->all($this->user());
    }

    public function openPromise(string $notificationId, ProfileAccess $profileAccess, RecordVisibilityQuery $recordVisibilityQuery, MarkNotificationsRead $markNotificationsRead): void
    {
        $notification = $this->notificationForUser($notificationId);
        $profileId = $this->snapshotId($notification, 'profile_id');
        $recordId = $this->snapshotId($notification, 'record_id');
        abort_if($profileId === null || $recordId === null, 404);
        $user = $this->user();
        $profile = $profileAccess->accessibleProfiles($user)->whereKey($profileId)->firstOrFail();
        $record = $recordVisibilityQuery->forProfile($profile, $user)
            ->whereKey($recordId)
            ->firstOrFail();
        $markNotificationsRead->one($this->user(), $notification);
        $this->redirectRoute('promises.show', ['profile' => $profile, 'record' => $record], navigate: true);
    }

    public function dismiss(string $notificationId, DismissReminder $dismissReminder, MarkNotificationsRead $markNotificationsRead): void
    {
        $notification = $this->notificationForUser($notificationId);
        $reminder = $this->reminderForNotification($notification);
        $dismissReminder->handle($this->user(), $reminder);
        $markNotificationsRead->one($this->user(), $notification);
    }

    public function snooze(string $notificationId, SnoozeReminder $snoozeReminder, MarkNotificationsRead $markNotificationsRead): void
    {
        $notification = $this->notificationForUser($notificationId);
        $reminder = $this->reminderForNotification($notification);
        $snoozeReminder->handle($this->user(), $reminder, SnoozeReminderData::fromInput([
            'until' => today($reminder->obligation->record->profile->timezone)->addDay()->toDateString(),
        ]));
        $markNotificationsRead->one($this->user(), $notification);
    }

    public function render(): View
    {
        $user = $this->user();
        $notifications = app(NotificationVisibilityQuery::class)->forUser($user)
            ->latest()
            ->get();

        $profileIds = $notifications->map(fn (DatabaseNotification $notification): ?string => $this->snapshotId($notification, 'profile_id'))
            ->filter(static fn (?string $id): bool => $id !== null)->unique()->values();
        $recordIds = $notifications->map(fn (DatabaseNotification $notification): ?string => $this->snapshotId($notification, 'record_id'))
            ->filter(static fn (?string $id): bool => $id !== null)->unique()->values();
        $profileAccess = app(ProfileAccess::class);
        $profiles = [];
        foreach ($profileIds->chunk(1000) as $ids) {
            foreach ($profileAccess->accessibleProfiles($user)->whereIn('id', $ids)->get() as $profile) {
                $profiles[(string) $profile->getKey()] = $profile;
            }
        }
        $recordVisibilityQuery = app(RecordVisibilityQuery::class);
        $records = [];
        foreach ($recordIds->chunk(1000) as $ids) {
            foreach ($recordVisibilityQuery->forUser(Record::query(), $user)->whereIn('id', $ids)->get() as $record) {
                $records[(string) $record->getKey()] = $record;
            }
        }

        $rows = $notifications->map(function (DatabaseNotification $notification) use ($profiles, $records): ?array {
            $type = NotificationType::tryFrom($notification->type);
            if ($type === null) {
                return null;
            }

            $data = $notification->data;
            $profileId = $this->snapshotId($notification, 'profile_id');
            $recordId = $this->snapshotId($notification, 'record_id');
            if ($profileId === null || $recordId === null) {
                return null;
            }
            $profile = $profiles[$profileId] ?? null;
            if ($profile === null) {
                return null;
            }
            $record = $records[$recordId] ?? null;
            if ($record === null || $record->profile_id !== $profile->getKey()) {
                return null;
            }

            $amounts = [];
            if ($type === NotificationType::ReminderDue) {
                foreach ((array) ($data['positions_snapshot'] ?? []) as $currency => $position) {
                    if (! is_string($currency) || ! Currency::isSupported($currency) || ! is_array($position)
                        || ! is_int($position['amount_minor'] ?? null) || $position['amount_minor'] <= 0
                        || ! is_string($position['direction'] ?? null)) {
                        continue;
                    }

                    $positionDirection = Direction::tryFrom($position['direction']);
                    if ($positionDirection !== null) {
                        $amounts[] = Money::display($position['amount_minor'], $currency).' · '.__('promises.directions.'.$positionDirection->value);
                    }
                }
            }

            $direction = is_string($data['direction_snapshot'] ?? null) ? Direction::tryFrom($data['direction_snapshot']) : null;
            $title = match ($type) {
                NotificationType::ReminderDue => (string) ($data['title'] ?? $record->title),
                NotificationType::ShareAcknowledged => __('app.share_acknowledged_notice', ['name' => (string) ($data['actor_name'] ?? __('app.unknown_sender'))]),
                NotificationType::ShareDisputed => __('app.share_disputed_notice', ['name' => (string) ($data['actor_name'] ?? __('app.unknown_sender'))]),
                NotificationType::ProposalSent => __('app.proposal_sent_notice', ['name' => (string) ($data['actor_name'] ?? __('app.unknown_sender'))]),
                NotificationType::ProposalAccepted => __('app.proposal_accepted_notice', ['name' => (string) ($data['actor_name'] ?? __('app.unknown_sender'))]),
                NotificationType::ProposalDeclined => __('app.proposal_declined_notice', ['name' => (string) ($data['actor_name'] ?? __('app.unknown_sender'))]),
                NotificationType::ProposalCountered => __('app.proposal_countered_notice', ['name' => (string) ($data['actor_name'] ?? __('app.unknown_sender'))]),
                NotificationType::ProposalExpired => __('app.proposal_expired_notice'),
                NotificationType::SharePaymentReported => __('app.share_payment_reported_notice', ['name' => (string) ($data['actor_name'] ?? __('app.unknown_sender'))]),
            };

            return [
                'id' => (string) $notification->getKey(),
                'type' => $type,
                'title' => $title,
                'record_title' => $record->title,
                'profile_name' => $profile->name,
                'amounts' => $amounts,
                'direction' => $direction === null ? null : __('promises.directions.'.$direction->value),
                'due_on' => $type === NotificationType::ReminderDue && isset($data['due_on_snapshot'])
                    ? Carbon::parse((string) $data['due_on_snapshot'])->format('d M Y')
                    : null,
                'age' => $notification->created_at?->diffForHumans(),
                'is_read' => $notification->read_at !== null,
            ];
        })->filter()->values();

        return view('livewire.notifications.index', ['notifications' => $rows])
            ->layout('layouts.app', ['title' => __('app.notifications_title')]);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function notificationForUser(string $notificationId): DatabaseNotification
    {
        abort_unless(Str::isUuid($notificationId), 404);

        return app(NotificationVisibilityQuery::class)->forUser($this->user())->whereKey($notificationId)->firstOrFail();
    }

    private function reminderForNotification(DatabaseNotification $notification): Reminder
    {
        abort_unless($notification->type === NotificationType::ReminderDue->value, 404);

        $reminderId = $this->snapshotId($notification, 'reminder_id');
        $recordId = $this->snapshotId($notification, 'record_id');
        $profileId = $this->snapshotId($notification, 'profile_id');
        abort_if($reminderId === null || $recordId === null || $profileId === null, 404);

        return Reminder::query()->whereKey($reminderId)
            ->whereHas('obligation.record', fn (Builder $query): Builder => $query->whereKey($recordId)->where('profile_id', $profileId))
            ->firstOrFail();
    }

    private function snapshotId(DatabaseNotification $notification, string $key): ?string
    {
        $id = $notification->data[$key] ?? null;

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }
}
