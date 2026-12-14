<?php

use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

test('application responses include baseline security headers', function () {
    $response = $this->get(route('home'));

    $response
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
        ->assertHeader('X-Frame-Options', 'DENY');
    expect($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
});

test('livewire runtime expression evaluation is allowed in every environment', function () {
    $localResponse = $this->get(route('home'));

    expect(config('livewire.csp_safe'))->toBeTrue()
        ->and($localResponse->headers->get('Content-Security-Policy'))->toContain("'unsafe-eval'");

    $this->app->detectEnvironment(fn () => 'production');
    $productionResponse = $this->get(route('home'));

    expect($productionResponse->headers->get('Content-Security-Policy'))->toContain("'unsafe-eval'");
});

test('authenticated financial pages are not stored by browser or shared caches', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $response = $this->actingAs($user)->get(route('today.index', $profile))->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
});
