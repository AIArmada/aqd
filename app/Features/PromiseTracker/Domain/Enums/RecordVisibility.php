<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum RecordVisibility: string
{
    case Shared = 'shared';
    case Private = 'private';

    public function partyOwnerId(string $creatorId): ?string
    {
        return $this === self::Private ? $creatorId : null;
    }
}
