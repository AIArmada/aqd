<?php

use App\Features\PromiseTracker\Models\Passkey;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkeys;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

beforeEach(function () {
    $this->requireFortifyFeature(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);
    Features::passkeys([
        'confirmPassword' => true,
    ]);
});

test('security settings page can be rendered', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'));

    $response->assertOk();

    $response->assertSee('Passkeys');
    $response->assertSee('No passkeys yet');
    $response->assertSee('Two-factor authentication');
    $response->assertSee('Enable 2FA');
});

test('security settings page requires password confirmation when enabled', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->get(route('security.edit'));

    $response->assertRedirect(route('password.confirm'));
});

test('security settings page renders without two factor when feature is disabled', function () {
    config(['fortify.features' => []]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->assertSee('Update password')
        ->assertDontSee('Manage your passkeys for passwordless sign-in')
        ->assertDontSee('Add a passkey to sign in without a password')
        ->assertDontSee('Two-factor authentication');
});

test('two factor authentication disabled when confirmation abandoned between requests', function () {
    $user = User::factory()->create();

    $user->forceFill([
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
        'two_factor_confirmed_at' => null,
    ])->save();

    $this->actingAs($user);

    $component = Livewire::test('pages::settings.security');

    $component->assertSet('twoFactorEnabled', false);

    $this->assertDatabaseHas('users', [
        'id' => $user->id,
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => null,
    ]);
});

test('password can be updated', function () {
    $user = User::factory()->create([
        'password' => Hash::make('password'),
    ]);

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.security')
        ->set('current_password', 'password')
        ->set('password', 'new-password')
        ->set('password_confirmation', 'new-password')
        ->call('updatePassword');

    $response->assertHasNoErrors();

    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

test('correct password must be provided to update password', function () {
    $user = User::factory()->create([
        'password' => Hash::make('password'),
    ]);

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.security')
        ->set('current_password', 'wrong-password')
        ->set('password', 'new-password')
        ->set('password_confirmation', 'new-password')
        ->call('updatePassword');

    $response->assertHasErrors(['current_password']);
});

test('native passkeys use UUID identifiers and owner scoped management', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'My device',
        'credential_id' => 'own-test-credential',
        'credential' => [],
    ]);
    $otherPasskey = $other->passkeys()->create([
        'name' => 'Other device',
        'credential_id' => 'other-test-credential',
        'credential' => [],
    ]);

    expect(Passkeys::passkeyModel())->toBe(Passkey::class)
        ->and(Passkeys::userModel())->toBe(User::class)
        ->and($passkey)->toBeInstanceOf(Passkey::class)
        ->and(Str::isUuid((string) $passkey->getKey()))->toBeTrue()
        ->and($passkey->user->getKey())->toBe($user->getKey())
        ->and($passkey->toArray())->not->toHaveKeys(['credential', 'credential_id']);

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.security')
        ->assertSee('My device')
        ->assertDontSee('Other device')
        ->call('confirmDelete', (string) $otherPasskey->getKey())
        ->assertStatus(404);

    Livewire::test('pages::settings.security')
        ->call('confirmDelete', (string) $passkey->getKey())
        ->assertSet('deletingPasskeyId', (string) $passkey->getKey())
        ->call('deletePasskey')
        ->assertHasNoErrors()
        ->assertDontSee('My device');

    expect($passkey->fresh())->toBeNull()
        ->and($otherPasskey->fresh())->not->toBeNull();
});
