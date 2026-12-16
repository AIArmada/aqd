<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Support;

use App\Features\Aqd\Domain\Enums\SupportAccessGrantStatus;
use App\Features\Aqd\Models\SupportAccessGrant;

final readonly class ExpireSupportAccessGrants
{
    public function handle(): int
    {
        return SupportAccessGrant::query()
            ->where('status', SupportAccessGrantStatus::Approved->value)
            ->whereNull('revoked_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => SupportAccessGrantStatus::Expired->value, 'updated_at' => now()]);
    }
}
