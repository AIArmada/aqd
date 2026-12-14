<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

use AIArmada\CommerceSupport\Features\UserPreferences\Api\NotificationChannel;

enum NotificationType: string
{
    case ReminderDue = 'reminder_due';
    case ShareAcknowledged = 'share_acknowledged';
    case ShareDisputed = 'share_disputed';
    case ProposalSent = 'proposal_sent';
    case ProposalAccepted = 'proposal_accepted';
    case ProposalDeclined = 'proposal_declined';
    case ProposalCountered = 'proposal_countered';
    case ProposalExpired = 'proposal_expired';
    case SharePaymentReported = 'share_payment_reported';

    /** @return list<NotificationChannel> */
    public function channels(): array
    {
        return match ($this) {
            self::ReminderDue => [NotificationChannel::InApp, NotificationChannel::Email],
            self::ShareAcknowledged, self::ShareDisputed, self::ProposalSent, self::ProposalAccepted, self::ProposalDeclined, self::ProposalCountered, self::ProposalExpired, self::SharePaymentReported => [NotificationChannel::InApp],
        };
    }
}
