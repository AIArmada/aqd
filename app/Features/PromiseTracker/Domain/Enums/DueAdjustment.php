<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum DueAdjustment: string
{
    case None = 'none';
    case Following = 'following';
    case Preceding = 'preceding';
    case ModifiedFollowing = 'modified_following';
}
