<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Auth;

use App\Features\Aqd\Models\AccountDeletionReview;
use App\Features\Aqd\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class CancelAccountDeletionReview
{
    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            AccountDeletionReview::query()->where('user_id', $locked->getKey())->delete();
        }, attempts: 3);
    }
}
