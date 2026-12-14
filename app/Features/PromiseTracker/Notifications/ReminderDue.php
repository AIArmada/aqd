<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Notifications;

use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ReminderChannel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class ReminderDue extends Notification
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly array $payload,
        public readonly ReminderChannel $channel = ReminderChannel::Database,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [$this->channel === ReminderChannel::Mail ? 'mail' : 'database'];
    }

    public function databaseType(object $notifiable): string
    {
        return NotificationType::ReminderDue->value;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->payload;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('app.reminder_email_subject'))
            ->line(__('app.reminder_email_body'))
            ->action(__('app.reminder_email_action'), route('home'));
    }
}
