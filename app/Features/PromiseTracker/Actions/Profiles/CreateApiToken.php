<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Actions\Data\CreateApiTokenData;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\ApiToken;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class CreateApiToken
{
    public function __construct(
        private readonly ProfileAccess $profileAccess,
        private readonly ActivityLogger $activityLogger,
    ) {}

    public function handle(User $user, FinancialProfile $profile, CreateApiTokenData $data): ApiToken
    {
        if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $profile, $data): ApiToken {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner])) {
                throw new AuthorizationException;
            }

            $token = Str::random(64);
            $apiToken = ApiToken::query()->create([
                'profile_id' => $profile->getKey(),
                'user_id' => $user->getKey(),
                'name' => $data->name,
                'token_hash' => hash('sha256', $token),
                'abilities' => $data->abilities,
                'expires_at' => now()->addDays(ApiToken::LIFETIME_DAYS),
            ]);
            $apiToken->setAttribute('plain_token', $token);
            $this->activityLogger->record($profile, $user, $apiToken, 'api_token_created', after: ['name' => $apiToken->name, 'abilities' => $data->abilities, 'expires_at' => $apiToken->expires_at->toIso8601String()]);

            return $apiToken;
        });
    }
}
