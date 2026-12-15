<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureItem;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class CaptureStoreController extends Controller
{
    public function store(Request $request, FinancialProfile $profile, CreateCaptureItem $createCaptureItem): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('createObligation', $profile);

        $row = $createCaptureItem->handle($user, $profile, CaptureItemData::fromInput($request->all()));

        return response()->json([
            'id' => $row->getKey(),
            'status' => $row->status->value,
            'unknown_fields' => $row->unknown_fields ?? [],
            'confidence_bps' => $row->confidence_bps,
        ], 201);
    }
}
