<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Queries;

use App\Features\Aqd\Domain\Enums\NotificationType;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

final readonly class NotificationVisibilityQuery
{
    public function __construct(private RecordVisibilityQuery $records) {}

    /** @return Builder<DatabaseNotification> */
    public function forUser(User $user): Builder
    {
        $records = $this->records->forUser(Record::query(), $user)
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
