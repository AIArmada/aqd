<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Middleware;

use App\Features\PromiseTracker\Actions\Auth\TouchApiToken;
use App\Features\PromiseTracker\Domain\Enums\ApiTokenAbility;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\ApiToken;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final readonly class HandleApiToken
{
    public function __construct(
        private ProfileAccess $profileAccess,
        private TouchApiToken $touchApiToken,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plainToken = $request->bearerToken();
        if ($plainToken === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        $hash = hash('sha256', $plainToken);
        $profileId = ApiToken::query()->where('token_hash', $hash)->value('profile_id');
        if (! is_string($profileId)) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        return DB::transaction(function () use ($request, $next, $hash, $profileId): Response {
            $profile = FinancialProfile::query()->whereKey($profileId)->lockForUpdate()->first();
            $token = ApiToken::query()->with('user')->where('profile_id', $profileId)->where('token_hash', $hash)->lockForUpdate()->first();

            if ($profile === null || $token === null || $profile->is_archived) {
                return response()->json(['message' => 'Authentication required.'], 401);
            }

            if ($this->profileAccess->role($token->user, $profile) !== MemberRole::Owner) {
                return response()->json(['message' => 'Authentication required.'], 401);
            }

            $ability = $request->isMethodSafe() ? ApiTokenAbility::Read : ApiTokenAbility::Write;
            if (! $token->allows($ability)) {
                return response()->json(['message' => "This token is not allowed to {$ability->value}."], 403);
            }

            $this->touchApiToken->handle($token);
            $request->setUserResolver(fn (): User => $token->user);
            $request->attributes->set('api_token', $token);
            $request->attributes->set('api_profile', $profile);

            return $next($request);
        });
    }
}
