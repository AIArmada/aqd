<?php

declare(strict_types=1);

namespace App\Features\Aqd\Policies;

use App\Features\Aqd\Domain\Enums\MemberRole;
use App\Features\Aqd\Domain\Enums\RecordVisibility;
use App\Features\Aqd\Domain\Queries\RecordVisibilityQuery;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Services\ProfileAccess;

class RecordPolicy
{
    public function view(User $user, Record $record): bool
    {
        return app(RecordVisibilityQuery::class)->forUser(Record::query(), $user)->whereKey($record->getKey())->exists();
    }

    public function update(User $user, Record $record): bool
    {
        return $this->view($user, $record)
            && app(ProfileAccess::class)->can($user, $record->profile, [MemberRole::Owner, MemberRole::Editor]);
    }

    public function changeVisibility(User $user, Record $record): bool
    {
        return $record->created_by === $user->getKey() && $this->update($user, $record);
    }

    public function delete(User $user, Record $record): bool
    {
        return $this->update($user, $record);
    }

    public function createShare(User $user, Record $record): bool
    {
        $record->loadMissing('profile');

        if (! $this->view($user, $record)) {
            return false;
        }

        if ($record->visibility === RecordVisibility::Private) {
            return $record->created_by === $user->getKey();
        }

        return app(ProfileAccess::class)->can($user, $record->profile, [MemberRole::Owner, MemberRole::Editor]);
    }
}
