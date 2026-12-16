<?php

use App\Features\Aqd\Domain\Enums\EntitlementStatus;
use App\Features\Aqd\Domain\Enums\EntitlementTier;
use App\Features\Aqd\Models\BillingEvent;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\ProfileEntitlement;
use App\Features\Aqd\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

pest()->use(RefreshDatabase::class);

function billingEventPayload(FinancialProfile $profile, array $overrides = []): string
{
    return json_encode(array_merge([
        'event_id' => 'evt-base',
        'profile_id' => $profile->getKey(),
        'tier' => 'plus',
        'status' => 'active',
        'current_period_ends_at' => now()->addDays(30)->toIso8601String(),
        'provider_reference' => 'sub_123',
        'sequence' => 1,
        'occurred_at' => now()->subMinute()->toIso8601String(),
    ], $overrides), JSON_THROW_ON_ERROR);
}

function postBillingEvent(string $payload): TestResponse
{
    $signature = hash_hmac('sha256', $payload, 'test-billing-secret');

    return test()->call('POST', '/webhooks/billing', [], [], [], ['HTTP_X_BILLING_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $payload);
}

beforeEach(function (): void {
    config(['aqd.billing.webhook_secret' => 'test-billing-secret']);
});

test('signed old activation replay after cancellation is recorded stale and does not reapply', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    $activationPayload = billingEventPayload($profile, ['event_id' => 'evt-activate', 'sequence' => 1]);

    postBillingEvent($activationPayload)
        ->assertOk()->assertJson(['status' => 'applied']);
    postBillingEvent(billingEventPayload($profile, [
        'event_id' => 'evt-cancel',
        'sequence' => 2,
        'status' => 'cancelled',
        'occurred_at' => now()->toIso8601String(),
    ]))->assertOk()->assertJson(['status' => 'applied']);

    expect(ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->firstOrFail()->status)
        ->toBe(EntitlementStatus::Cancelled);

    // Re-delivery of the byte-identical signed activation must not resurrect
    // the entitlement, even after the clock rolls over.
    Carbon::setTestNow(now()->addSeconds(2));

    try {
        postBillingEvent($activationPayload)
            ->assertOk()->assertJson(['status' => 'duplicate']);
    } finally {
        Carbon::setTestNow();
    }
    expect(ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->firstOrFail()->status)
        ->toBe(EntitlementStatus::Cancelled);

    // A new event id carrying the old sequence is stale, not applied.
    postBillingEvent(billingEventPayload($profile, ['event_id' => 'evt-activate-again', 'sequence' => 1]))
        ->assertOk()->assertJson(['status' => 'stale']);
    expect(ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->firstOrFail()->status)
        ->toBe(EntitlementStatus::Cancelled)
        ->and(BillingEvent::query()->where('event_id', 'evt-activate-again')->firstOrFail()->applied)->toBeFalse();
});

test('same event id with a different payload is rejected as a conflict', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    postBillingEvent(billingEventPayload($profile))->assertOk()->assertJson(['status' => 'applied']);

    postBillingEvent(billingEventPayload($profile, ['tier' => 'family', 'sequence' => 9]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('event');

    expect(ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->firstOrFail()->tier)
        ->toBe(EntitlementTier::Plus)
        ->and(BillingEvent::query()->count())->toBe(1);
});

test('duplicate deliveries apply exactly once behind the durable event unique key', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $payload = billingEventPayload($profile, ['event_id' => 'evt-concurrent']);
    $signature = hash_hmac('sha256', $payload, 'test-billing-secret');

    $this->call('POST', '/webhooks/billing', [], [], [], ['HTTP_X_BILLING_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $payload)
        ->assertOk()->assertJson(['status' => 'applied']);
    $this->call('POST', '/webhooks/billing', [], [], [], ['HTTP_X_BILLING_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $payload)
        ->assertOk()->assertJson(['status' => 'duplicate']);

    expect(BillingEvent::query()->where('event_id', 'evt-concurrent')->count())->toBe(1)
        ->and($profile->activityEntries()->where('action', 'profile_entitlement_set')->count())->toBe(1);

    // The unique (profile, event) key is the concurrent-delivery backstop
    // behind the per-profile lock taken by the action.
    expect(fn () => BillingEvent::query()->create([
        'financial_profile_id' => $profile->getKey(),
        'event_id' => 'evt-concurrent',
        'request_hash' => hash('sha256', 'other'),
        'sequence' => 99,
        'occurred_at' => now(),
        'tier' => EntitlementTier::Plus,
        'status' => EntitlementStatus::Active,
        'applied' => false,
    ]))->toThrow(QueryException::class);
});

test('invalid sequence and invalid or future event dates are rejected before applying', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    postBillingEvent(billingEventPayload($profile, ['event_id' => 'evt-bad-seq', 'sequence' => 'one']))
        ->assertUnprocessable()->assertJsonValidationErrors('sequence');
    postBillingEvent(billingEventPayload($profile, ['event_id' => 'evt-bad-date', 'occurred_at' => 'not-a-date']))
        ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
    postBillingEvent(billingEventPayload($profile, ['event_id' => 'evt-future', 'occurred_at' => now()->addDay()->toIso8601String()]))
        ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
    postBillingEvent(billingEventPayload($profile, ['event_id' => 'evt-bad-ends', 'current_period_ends_at' => '2026-13-40T99:99:99Z']))
        ->assertUnprocessable()->assertJsonValidationErrors('current_period_ends_at');

    expect(BillingEvent::query()->count())->toBe(0)
        ->and(ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->exists())->toBeFalse();
});

test('equal sequence ordering uses event time then event id deterministically', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $time = now()->subMinutes(5);

    postBillingEvent(billingEventPayload($profile, [
        'event_id' => 'evt-tie-b',
        'sequence' => 3,
        'occurred_at' => $time->toIso8601String(),
    ]))->assertOk()->assertJson(['status' => 'applied']);

    postBillingEvent(billingEventPayload($profile, [
        'event_id' => 'evt-tie-a',
        'sequence' => 3,
        'occurred_at' => $time->toIso8601String(),
        'tier' => 'family',
    ]))->assertOk()->assertJson(['status' => 'stale']);

    postBillingEvent(billingEventPayload($profile, [
        'event_id' => 'evt-tie-c',
        'sequence' => 3,
        'occurred_at' => $time->addMinute()->toIso8601String(),
        'tier' => 'family',
    ]))->assertOk()->assertJson(['status' => 'applied']);

    expect(ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->firstOrFail()->tier)
        ->toBe(EntitlementTier::Family);
});

test('free tier events never lock out records or exports', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();

    postBillingEvent(billingEventPayload($profile, [
        'event_id' => 'evt-free',
        'tier' => 'free',
        'status' => 'cancelled',
    ]))->assertOk()->assertJson(['status' => 'applied']);

    $entitlement = ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->firstOrFail();
    expect($entitlement->effectiveTier())->toBe(EntitlementTier::Free)
        ->and($entitlement->isEntitled())->toBeFalse();

    $this->actingAs($owner)->get(route('profile.exports.csv', $profile))->assertOk();
    $this->actingAs($owner)->get(route('today.index', $profile))->assertOk();
});
