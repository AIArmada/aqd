<?php

declare(strict_types=1);

namespace App\Features\Aqd\EntryPoints\Http\Controllers\HttpApi\V1;

use App\Features\Aqd\Domain\Enums\PartyStatus;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\Party;
use App\Features\Aqd\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PeopleController
{
    public function index(Request $request): JsonResponse
    {
        $profile = $request->attributes->get('api_profile');
        abort_unless($profile instanceof FinancialProfile, 401);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json(['data' => $profile->parties()->visibleTo($user)->where('status', PartyStatus::Active->value)->orderBy('display_name')->get()->map(static fn (Party $party): array => [
            'id' => $party->getKey(),
            'name' => $party->display_name,
            'kind' => $party->kind->value,
            'visibility' => $party->private_owner_id === null ? 'shared' : 'private',
        ])->values()]);
    }
}
