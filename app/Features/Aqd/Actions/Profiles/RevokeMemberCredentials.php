<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Profiles;

use App\Features\Aqd\Domain\StringNormalizer;
use App\Features\Aqd\Models\ApiToken;
use App\Features\Aqd\Models\ProfileInvite;
use App\Features\Aqd\Models\ProfileMember;
use App\Features\Aqd\Models\ProfileOwnershipOffer;
use App\Features\Aqd\Models\RecordShare;
use Illuminate\Database\Eloquent\Builder;

final readonly class RevokeMemberCredentials
{
    public function handle(ProfileMember $member): void
    {
        ProfileOwnershipOffer::query()->where('recipient_member_id', $member->getKey())->delete();

        RecordShare::query()
            ->where('created_by', $member->user_id)
            ->whereHas('record', fn (Builder $records): Builder => $records->where('profile_id', $member->profile_id))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        ApiToken::query()
            ->where('profile_id', $member->profile_id)
            ->where('user_id', $member->user_id)
            ->delete();

        $member->loadMissing('user');
        if ($member->user !== null) {
            ProfileInvite::query()
                ->where('profile_id', $member->profile_id)
                ->where('email', StringNormalizer::lowercase($member->user->email))
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }
    }
}
