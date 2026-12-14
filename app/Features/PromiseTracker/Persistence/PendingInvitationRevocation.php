<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Models\ProfileInvite;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class PendingInvitationRevocation
{
    public function handle(ProfileInvite $invite): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Invitation revocation requires a transaction.');
        }

        if (! $invite->isUsable()) {
            throw ValidationException::withMessages(['invite' => __('app.invitation_unavailable')]);
        }

        $invite->forceFill(['revoked_at' => now()])->save();
    }
}
