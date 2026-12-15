<?php

use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

test('missing pages render the branded localized not found page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/this-page-does-not-exist')
        ->assertNotFound()
        ->assertSee(__('app.error_404_title'))
        ->assertSee(__('app.error_404_body'), false)
        ->assertSee(config('app.name'));
});
