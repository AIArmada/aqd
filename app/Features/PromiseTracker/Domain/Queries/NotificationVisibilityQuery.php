<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

final readonly class NotificationVisibilityQuery
{
    public function __construct(
        private RecordVisibilityQuery $records,
        private ProfileAccess $profiles,
    ) {}

    /** @return Builder<DatabaseNotification> */
    public function forUser(User $user): Builder
    {
        $records = $this->records->forUser(Record::query(), $user)
            ->whereIn('records.profile_id', $this->profiles->accessibleProfiles($user)->reorder()->select('id'))
            ->whereRaw("records.id::text = (CASE WHEN notifications.data IS JSON THEN notifications.data::jsonb END)->>'record_id'")
            ->whereRaw("records.profile_id::text = (CASE WHEN notifications.data IS JSON THEN notifications.data::jsonb END)->>'profile_id'")
            ->select('records.id');

        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->getKey())
            ->whereIn('type', array_column(NotificationType::cases(), 'value'))
            ->whereExists($records);
    }
}
