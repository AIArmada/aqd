<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Policies;

use App\Features\PromiseTracker\Models\AccountDeletionReview;
use App\Features\PromiseTracker\Models\User;

final class AccountDeletionReviewPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('accountDeletionReview.viewAny');
    }

    public function view(User $user, AccountDeletionReview $review): bool
    {
        return $user->can('accountDeletionReview.viewAny');
    }

    public function review(User $user, AccountDeletionReview $review): bool
    {
        return $user->can('accountDeletionReview.review')
            && $review->user_id !== $user->getKey()
            && $review->reviewed_at === null;
    }
}
