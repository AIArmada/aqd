<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Imports;

use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class DismissImportRow
{
    public function __construct(private readonly ProfileAccess $profileAccess) {}

    public function handle(User $user, ImportRow $row): ImportRow
    {
        $row->loadMissing('batch.profile');
        if ($row->batch->created_by !== $user->getKey() || ! $this->profileAccess->can($user, $row->batch->profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $row): ImportRow {
            $profile = FinancialProfile::query()->whereKey($row->batch->profile_id)->lockForUpdate()->firstOrFail();
            if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }
            $locked = ImportRow::query()->whereKey($row->getKey())->lockForUpdate()->firstOrFail();
            $locked->loadMissing('batch');
            if ($locked->batch->created_by !== $user->getKey() || $locked->batch->profile_id !== $profile->getKey()) {
                throw new AuthorizationException;
            }
            if ($locked->status !== ImportRowStatus::Pending) {
                throw ValidationException::withMessages(['row' => 'Only pending import rows can be dismissed.']);
            }
            $locked->forceFill(['status' => ImportRowStatus::Dismissed])->save();

            return $locked->refresh();
        });
    }
}
