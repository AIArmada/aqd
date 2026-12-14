<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Notifications;

use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use Illuminate\Notifications\Notification;

final class ProposalActivity extends Notification
{
    /** @param array<string, mixed> $payload */
    public function __construct(public readonly array $payload) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        $type = NotificationType::tryFrom(is_string($this->payload['type'] ?? null) ? $this->payload['type'] : '');

        return ($type ?? NotificationType::ProposalSent)->value;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->payload;
    }
}
