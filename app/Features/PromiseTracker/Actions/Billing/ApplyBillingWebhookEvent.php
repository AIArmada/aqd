<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Billing;

use App\Features\PromiseTracker\Actions\Profiles\SetProfileEntitlement;
use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use App\Features\PromiseTracker\Models\BillingEvent;
use App\Features\PromiseTracker\Models\FinancialProfile;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ApplyBillingWebhookEvent
{
    public function __construct(private readonly SetProfileEntitlement $setEntitlement) {}

    /**
     * Applies one signed provider event durably and monotonically.
     *
     * Returns `applied`, `duplicate` or `stale`.
     */
    public function handle(
        FinancialProfile $profile,
        string $eventId,
        EntitlementTier $tier,
        EntitlementStatus $status,
        ?Carbon $currentPeriodEndsAt,
        ?string $providerReference,
        int $sequence,
        Carbon $occurredAt,
    ): string {
        $hash = $this->requestHash($eventId, $tier, $status, $currentPeriodEndsAt, $providerReference, $sequence, $occurredAt);

        return DB::transaction(function () use ($profile, $eventId, $tier, $status, $currentPeriodEndsAt, $providerReference, $sequence, $occurredAt, $hash): string {
            $lockedProfile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();

            $existing = BillingEvent::query()
                ->where('financial_profile_id', $lockedProfile->getKey())
                ->where('event_id', $eventId)
                ->first();
            if ($existing !== null) {
                return $this->resolveExisting($existing, $hash);
            }

            $applied = $this->isNewer($lockedProfile, $sequence, $occurredAt, $eventId);

            try {
                DB::transaction(function () use ($lockedProfile, $eventId, $tier, $status, $currentPeriodEndsAt, $providerReference, $sequence, $occurredAt, $hash, $applied): void {
                    BillingEvent::query()->create([
                        'financial_profile_id' => $lockedProfile->getKey(),
                        'event_id' => $eventId,
                        'request_hash' => $hash,
                        'sequence' => $sequence,
                        'occurred_at' => $occurredAt,
                        'tier' => $tier,
                        'status' => $status,
                        'current_period_ends_at' => $currentPeriodEndsAt,
                        'provider_reference' => $providerReference,
                        'applied' => $applied,
                    ]);
                });
            } catch (QueryException $exception) {
                if ((string) $exception->getCode() !== '23505') {
                    throw $exception;
                }

                $existing = BillingEvent::query()
                    ->where('financial_profile_id', $lockedProfile->getKey())
                    ->where('event_id', $eventId)
                    ->firstOrFail();

                return $this->resolveExisting($existing, $hash);
            }

            if (! $applied) {
                return 'stale';
            }

            $this->setEntitlement->handle($lockedProfile, $tier, $status, $currentPeriodEndsAt, $providerReference);

            return 'applied';
        });
    }

    private function resolveExisting(BillingEvent $existing, string $hash): string
    {
        if (! hash_equals($existing->request_hash, $hash)) {
            throw ValidationException::withMessages(['event' => 'This billing event was already recorded with different details.']);
        }

        return 'duplicate';
    }

    private function isNewer(FinancialProfile $profile, int $sequence, Carbon $occurredAt, string $eventId): bool
    {
        $last = BillingEvent::query()
            ->where('financial_profile_id', $profile->getKey())
            ->where('applied', true)
            ->orderByDesc('sequence')
            ->orderByDesc('occurred_at')
            ->orderByDesc('event_id')
            ->first();

        if ($last === null) {
            return true;
        }

        if ($sequence !== $last->sequence) {
            return $sequence > $last->sequence;
        }

        if (! $occurredAt->equalTo($last->occurred_at)) {
            return $occurredAt->gt($last->occurred_at);
        }

        return strcmp($eventId, $last->event_id) > 0;
    }

    private function requestHash(string $eventId, EntitlementTier $tier, EntitlementStatus $status, ?Carbon $currentPeriodEndsAt, ?string $providerReference, int $sequence, Carbon $occurredAt): string
    {
        return hash('sha256', (string) json_encode([
            'event_id' => $eventId,
            'tier' => $tier->value,
            'status' => $status->value,
            'current_period_ends_at' => $currentPeriodEndsAt?->copy()->utc()->toIso8601String(),
            'provider_reference' => $providerReference,
            'sequence' => $sequence,
            'occurred_at' => $occurredAt->copy()->utc()->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
    }
}
