<?php

use App\Features\PromiseTracker\Actions\Auth\SeedDemoAccount;
use App\Features\PromiseTracker\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

pest()->use(RefreshDatabase::class);

test('production seeding never creates or resets a demo identity', function () {
    $previous = app()->environment();
    app()->instance('env', 'production');

    try {
        $this->seed(DatabaseSeeder::class);
        expect(User::query()->where('email', 'test@example.com')->exists())->toBeFalse();

        $existing = User::factory()->create(['email' => 'test@example.com', 'password' => 'existing-secret', 'name' => 'Existing account']);
        $this->seed(DatabaseSeeder::class);

        expect($existing->refresh()->name)->toBe('Existing account')
            ->and(Hash::check('existing-secret', $existing->password))->toBeTrue()
            ->and($existing->hasAnyRole(User::STAFF_ROLES))->toBeFalse();

        expect(fn () => app(SeedDemoAccount::class)->handle())->toThrow(RuntimeException::class);
    } finally {
        app()->instance('env', $previous);
    }
});

test('repeated local demo seeding preserves existing credentials', function () {
    $existing = User::factory()->create(['email' => 'test@example.com', 'password' => 'existing-secret', 'name' => 'Existing account']);

    [$seeded] = app(SeedDemoAccount::class)->handle();

    expect($seeded->getKey())->toBe($existing->getKey())
        ->and($seeded->name)->toBe('Existing account')
        ->and(Hash::check('existing-secret', $seeded->password))->toBeTrue();
});
