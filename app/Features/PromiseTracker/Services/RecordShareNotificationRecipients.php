<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Services;

use AIArmada\CommerceSupport\Features\UserPreferences\Api\NotificationChannel;
use App\Features\PromiseTracker\Actions\Profiles\SetNotificationPreference;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

final readonly class RecordShareNotificationRecipients
{
    public function __construct(private SetNotificationPreference $preferences) {}

    /** @return Collection<int, User> */
    public function forRecord(Record $record, NotificationType $type): Collection
    {
        $record->loadMissing('profile.members');
        $profile = $record->profile;
        $recipientIds = $profile->members
            ->filter(static fn (ProfileMember $member): bool => $member->accepted_at !== null && $member->revoked_at === null)
            ->pluck('user_id')
            ->push($profile->owner_user_id)
            ->unique()
            ->values();

        return User::query()
            ->whereIn('id', $recipientIds)
            ->whereDoesntHave('notificationPreferences', function (Builder $query) use ($type): void {
                $query->where('category', $type->value)
                    ->where('channel', NotificationChannel::InApp->value)
                    ->where('is_enabled', false);
            })
            ->get()
            ->filter(fn (User $user): bool => Gate::forUser($user)->allows('view', $record)
                && ! $this->preferences->isQuietNow($user, $type, NotificationChannel::InApp, CarbonImmutable::now((string) $profile->timezone)))
            ->values();
    }
}
