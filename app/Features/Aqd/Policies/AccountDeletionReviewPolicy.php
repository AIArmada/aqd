<?php

declare(strict_types=1);

namespace App\Features\Aqd\Policies;

use App\Features\Aqd\Models\AccountDeletionReview;
use App\Features\Aqd\Models\User;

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
