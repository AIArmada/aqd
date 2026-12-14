<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Notifications;

use App\Features\PromiseTracker\Domain\Queries\NotificationVisibilityQuery;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

final readonly class MarkNotificationsRead
{
    public function __construct(private NotificationVisibilityQuery $visibility) {}

    public function one(User $user, DatabaseNotification $notification): void
    {
        DB::table('notifications')
            ->whereIn('id', $this->visibility->forUser($user)->whereKey($notification->getKey())->select('notifications.id'))
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]);
    }

    public function all(User $user): void
    {
        DB::table('notifications')
            ->whereIn('id', $this->visibility->forUser($user)->select('notifications.id'))
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]);
    }
}
