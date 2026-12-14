<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Auth;

use App\Features\PromiseTracker\Models\AccountDeletionReview;
use App\Features\PromiseTracker\Models\User;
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
