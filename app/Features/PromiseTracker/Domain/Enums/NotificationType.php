<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

use AIArmada\CommerceSupport\Features\UserPreferences\Api\NotificationChannel;

enum NotificationType: string
{
    case ReminderDue = 'reminder_due';
    case ShareAcknowledged = 'share_acknowledged';
    case ShareDisputed = 'share_disputed';

    /** @return list<NotificationChannel> */
    public function channels(): array
    {
        return match ($this) {
            self::ReminderDue => [NotificationChannel::InApp, NotificationChannel::Email],
            self::ShareAcknowledged, self::ShareDisputed => [NotificationChannel::InApp],
        };
    }
}
