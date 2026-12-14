<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\SaveNotificationPreference;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\NotificationPreference;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class SetNotificationPreference
{
    public function __construct(private SaveNotificationPreference $save) {}

    public function isEnabled(User $user, NotificationType $type): bool
    {
        return ! NotificationPreference::query()
            ->whereMorphedTo('user', $user)
            ->where('category', $type->value)
            ->whereIn('channel', array_map(static fn ($channel): string => $channel->value, $type->channels()))
            ->where('is_enabled', false)
            ->exists();
    }

    public function handle(User $user, NotificationType $type, bool $enabled): void
    {
        DB::transaction(function () use ($user, $type, $enabled): void {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            foreach ($type->channels() as $channel) {
                $preference = NotificationPreference::query()
                    ->whereMorphedTo('user', $locked)
                    ->where('category', $type->value)
                    ->where('channel', $channel->value)
                    ->first();

                $this->save->execute($locked, [
                    'category' => $type->value,
                    'channel' => $channel->value,
                    'is_enabled' => $enabled,
                ], $preference?->id);
            }
        });
    }
}
