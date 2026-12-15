<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Billing\ApplyBillingWebhookEvent;
use App\Features\PromiseTracker\Domain\Billing\BillingProvider;
use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use App\Features\PromiseTracker\Models\FinancialProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

final class BillingWebhookController extends Controller
{
    private const int MAX_BODY_BYTES = 65_536;

    private const int MAX_SEQUENCE = 9_007_199_254_740_991;

    private const int FUTURE_SKEW_SECONDS = 300;

    public function store(Request $request, BillingProvider $provider, ApplyBillingWebhookEvent $applyEvent): JsonResponse
    {
        try {
            return $this->handleBillingEvent($request, $provider, $applyEvent);
        } catch (ValidationException $exception) {
            return response()->json(['message' => 'The billing event is invalid.', 'errors' => $exception->errors()], 422);
        }
    }

    private function handleBillingEvent(Request $request, BillingProvider $provider, ApplyBillingWebhookEvent $applyEvent): JsonResponse
    {
        if (! $provider->isConfigured()) {
            return response()->json(['error' => 'billing_not_configured'], 503);
        }

        $rawBody = $request->getContent();
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            throw ValidationException::withMessages(['event' => 'The billing event is too large.']);
        }

        $signature = $request->header('X-Billing-Signature');
        if (! $provider->verifyWebhookSignature($rawBody, is_string($signature) ? $signature : null)) {
            return response()->json(['error' => 'invalid_signature'], 401);
        }

        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();

        $tier = EntitlementTier::tryFrom(is_string($payload['tier'] ?? null) ? $payload['tier'] : '');
        $status = EntitlementStatus::tryFrom(is_string($payload['status'] ?? null) ? $payload['status'] : '');
        $profileId = is_string($payload['profile_id'] ?? null) ? $payload['profile_id'] : '';
        $eventId = is_string($payload['event_id'] ?? null) ? trim($payload['event_id']) : '';
        $sequence = $payload['sequence'] ?? null;

        if ($tier === null || $status === null || $profileId === '' || $eventId === '' || strlen($eventId) > 128) {
            throw ValidationException::withMessages(['event' => 'The billing event is incomplete.']);
        }

        if (! is_int($sequence) || $sequence < 0 || $sequence > self::MAX_SEQUENCE) {
            throw ValidationException::withMessages(['sequence' => 'The billing event sequence is invalid.']);
        }

        $occurredAt = $this->parseStrictDateTime($payload['occurred_at'] ?? null, 'occurred_at');
        if ($occurredAt->gt(now()->addSeconds(self::FUTURE_SKEW_SECONDS))) {
            throw ValidationException::withMessages(['occurred_at' => 'The billing event time cannot be in the future.']);
        }

        $endsAt = null;
        if (array_key_exists('current_period_ends_at', $payload) && $payload['current_period_ends_at'] !== null && $payload['current_period_ends_at'] !== '') {
            $endsAt = $this->parseStrictDateTime($payload['current_period_ends_at'], 'current_period_ends_at');
        }

        $reference = null;
        if (is_string($payload['provider_reference'] ?? null) && $payload['provider_reference'] !== '') {
            if (strlen($payload['provider_reference']) > 255) {
                throw ValidationException::withMessages(['provider_reference' => 'The provider reference is too long.']);
            }
            $reference = $payload['provider_reference'];
        } elseif (array_key_exists('provider_reference', $payload) && $payload['provider_reference'] !== null && ! is_string($payload['provider_reference'])) {
            throw ValidationException::withMessages(['provider_reference' => 'The provider reference is invalid.']);
        }

        $profile = FinancialProfile::query()->whereKey($profileId)->firstOrFail();

        $result = $applyEvent->handle($profile, $eventId, $tier, $status, $endsAt, $reference, $sequence, $occurredAt);

        return response()->json(['status' => $result]);
    }

    private function parseStrictDateTime(mixed $value, string $field): Carbon
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/', $value) !== 1) {
            throw ValidationException::withMessages([$field => 'The billing event date is invalid.']);
        }

        try {
            $parsed = Carbon::parse($value);
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => 'The billing event date is invalid.']);
        }

        if ($parsed->format('Y-m-d\TH:i:s') !== substr($value, 0, 19)) {
            throw ValidationException::withMessages([$field => 'The billing event date is invalid.']);
        }

        return $parsed;
    }
}
