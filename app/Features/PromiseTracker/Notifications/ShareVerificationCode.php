<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class ShareVerificationCode extends Notification
{
    public function __construct(
        public readonly string $code,
        public readonly string $recordTitle,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('share.verification_email_subject'))
            ->line(__('share.verification_email_body', ['code' => $this->code, 'title' => $this->recordTitle]))
            ->line(__('share.verification_email_expiry'));
    }
}
