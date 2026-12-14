<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Staff;

use App\Features\PromiseTracker\Domain\Queries\AccountDeletionReadiness;
use App\Features\PromiseTracker\Models\AccountDeletionReview;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class ReviewAccountDeletion
{
    public function __construct(private AccountDeletionReadiness $readiness, private SupportAuditLogger $audit) {}

    public function handle(User $actor, AccountDeletionReview $review): AccountDeletionReview
    {
        Gate::forUser($actor)->authorize('review', $review);

        return DB::transaction(function () use ($actor, $review): AccountDeletionReview {
            $accounts = User::query()->whereKey([$actor->getKey(), $review->user_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $accounts->get($actor->getKey());
            $user = $accounts->get($review->user_id);
            abort_unless($actor instanceof User, 403);
            abort_unless($user instanceof User, 404);
            $locked = AccountDeletionReview::query()->whereKey($review->getKey())->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('review', $locked);

            $blockers = $this->readiness->blockers($user, lockAffectedProfiles: true);
            $locked->update(['blockers' => $blockers, 'reviewed_at' => now()]);
            $this->audit->record($actor, 'account_deletion.reviewed', subject: $locked, metadata: [
                'status' => $blockers === [] ? 'clear' : 'blocked',
                'count' => count($blockers),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }
}
