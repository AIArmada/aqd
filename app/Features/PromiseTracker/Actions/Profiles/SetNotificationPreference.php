<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\SaveNotificationPreference;
use AIArmada\CommerceSupport\Features\UserPreferences\Api\NotificationChannel;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\NotificationPreference;
use App\Features\PromiseTracker\Domain\Communication\QuietHours;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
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

    /** @return array{start: string, end: string}|null */
    public function quietHours(User $user): ?array
    {
        $preference = NotificationPreference::query()
            ->whereMorphedTo('user', $user)
            ->whereNotNull('quiet_hours_start')
            ->whereNotNull('quiet_hours_end')
            ->orderBy('category')
            ->orderBy('channel')
            ->first();

        return $preference === null ? null : [
            'start' => substr((string) $preference->quiet_hours_start, 0, 5),
            'end' => substr((string) $preference->quiet_hours_end, 0, 5),
        ];
    }

    /** @return array{start: string, end: string}|null */
    public function quietWindowFor(User $user, NotificationType $type, NotificationChannel $channel): ?array
    {
        $preference = NotificationPreference::query()
            ->whereMorphedTo('user', $user)
            ->where('category', $type->value)
            ->where('channel', $channel->value)
            ->whereNotNull('quiet_hours_start')
            ->whereNotNull('quiet_hours_end')
            ->first();

        return $preference === null ? null : [
            'start' => substr((string) $preference->quiet_hours_start, 0, 5),
            'end' => substr((string) $preference->quiet_hours_end, 0, 5),
        ];
    }

    public function isQuietNow(User $user, NotificationType $type, NotificationChannel $channel, CarbonImmutable $now): bool
    {
        $window = $this->quietWindowFor($user, $type, $channel);

        return $window !== null && QuietHours::contains($window['start'], $window['end'], $now->format('H:i'));
    }

    public function setQuietHours(User $user, ?string $start, ?string $end): void
    {
        QuietHours::assertValid($start, $end);

        DB::transaction(function () use ($user, $start, $end): void {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            foreach (NotificationType::cases() as $type) {
                foreach ($type->channels() as $channel) {
                    $preference = NotificationPreference::query()
                        ->whereMorphedTo('user', $locked)
                        ->where('category', $type->value)
                        ->where('channel', $channel->value)
                        ->first();

                    $this->save->execute($locked, [
                        'category' => $type->value,
                        'channel' => $channel->value,
                        'is_enabled' => $preference === null ? true : $preference->is_enabled,
                        'quiet_hours_start' => $start,
                        'quiet_hours_end' => $end,
                    ], $preference?->id);
                }
            }
        });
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
