<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class ContinuityVerificationCode extends Notification
{
    public function __construct(
        public readonly string $code,
        public readonly string $context,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('legacy.verification_email_subject'))
            ->line(__('legacy.verification_email_body', ['code' => $this->code, 'context' => $this->context]))
            ->line(__('legacy.verification_email_expiry'));
    }
}
