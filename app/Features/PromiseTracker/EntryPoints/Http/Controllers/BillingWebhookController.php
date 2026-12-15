<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Profiles\SetProfileEntitlement;
use App\Features\PromiseTracker\Domain\Billing\BillingProvider;
use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileEntitlement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class BillingWebhookController extends Controller
{
    public function store(Request $request, BillingProvider $provider, SetProfileEntitlement $setEntitlement): JsonResponse
    {
        if (! $provider->isConfigured()) {
            return response()->json(['error' => 'billing_not_configured'], 503);
        }

        $rawBody = $request->getContent();
        $signature = $request->header('X-Billing-Signature');
        if (! $provider->verifyWebhookSignature($rawBody, is_string($signature) ? $signature : null)) {
            return response()->json(['error' => 'invalid_signature'], 401);
        }

        /** @var array{event_id?: string, profile_id?: string, tier?: string, status?: string, current_period_ends_at?: string|null, provider_reference?: string|null} $payload */
        $payload = $request->json()->all();
        $tier = EntitlementTier::tryFrom(is_string($payload['tier'] ?? null) ? $payload['tier'] : '');
        $status = EntitlementStatus::tryFrom(is_string($payload['status'] ?? null) ? $payload['status'] : '');
        $profileId = is_string($payload['profile_id'] ?? null) ? $payload['profile_id'] : '';
        if ($tier === null || $status === null || $profileId === '' || ! is_string($payload['event_id'] ?? null) || $payload['event_id'] === '') {
            throw ValidationException::withMessages(['event' => 'The billing event is incomplete.']);
        }

        $profile = FinancialProfile::query()->whereKey($profileId)->firstOrFail();
        $endsAt = is_string($payload['current_period_ends_at'] ?? null) && $payload['current_period_ends_at'] !== ''
            ? Carbon::parse($payload['current_period_ends_at'])
            : null;
        $reference = is_string($payload['provider_reference'] ?? null) && $payload['provider_reference'] !== ''
            ? $payload['provider_reference']
            : $payload['event_id'];

        $existing = ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->first();
        if ($existing !== null
            && $existing->tier === $tier
            && $existing->status === $status
            && $existing->provider_reference === $reference
            && (($existing->current_period_ends_at === null && $endsAt === null) || ($existing->current_period_ends_at !== null && $endsAt !== null && $existing->current_period_ends_at->equalTo($endsAt)))) {
            return response()->json(['status' => 'duplicate']);
        }

        $setEntitlement->handle($profile, $tier, $status, $endsAt, $reference);

        return response()->json(['status' => 'applied']);
    }
}
