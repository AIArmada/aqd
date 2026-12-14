<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Auth;

use App\Features\PromiseTracker\Domain\Queries\AccountDeletionReadiness;
use App\Features\PromiseTracker\Models\AccountDeletionReview;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class RequestAccountDeletionReview
{
    public function __construct(private AccountDeletionReadiness $readiness) {}

    public function handle(User $user): AccountDeletionReview
    {
        return DB::transaction(function () use ($user): AccountDeletionReview {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($locked->hasVerifiedEmail(), 403);
            $blockers = $this->readiness->blockers($locked, lockAffectedProfiles: true);
            if (array_diff($blockers, ['app.account_deletion_evidence_review']) === []) {
                throw ValidationException::withMessages(['account' => __('app.account_deletion_review_unnecessary')]);
            }

            $existing = AccountDeletionReview::query()->where('user_id', $locked->getKey())->lockForUpdate()->first();
            if ($existing !== null && $existing->reviewed_at === null) {
                return $existing;
            }

            return AccountDeletionReview::query()->updateOrCreate(
                ['user_id' => $locked->getKey()],
                ['blockers' => $blockers, 'reviewed_at' => null],
            );
        }, attempts: 3);
    }
}
