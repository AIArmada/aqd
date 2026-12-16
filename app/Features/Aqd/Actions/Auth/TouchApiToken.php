<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Auth;

use App\Features\Aqd\Models\ApiToken;

final readonly class TouchApiToken
{
    public function handle(ApiToken $token): void
    {
        $token->forceFill(['last_used_at' => now()])->save();
    }
}
