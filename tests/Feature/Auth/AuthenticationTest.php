<?php

use App\Features\PromiseTracker\Actions\Auth\ResetUserPassword;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;

pest()->use(RefreshDatabase::class);

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home', absolute: false));

    $this->assertAuthenticated();
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertSessionHasErrorsIn('email');

    $this->assertGuest();
});

test('users with two factor enabled are redirected to two factor challenge', function () {
    $this->requireFortifyFeature(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});

test('Malay authentication screens and native validation errors use the selected language', function () {
    $this->from(route('login'))->get(route('locale.switch', ['locale' => 'ms']))->assertRedirect(route('login'));
    $this->get(route('login'))->assertOk()
        ->assertSee('Log masuk ke akaun anda')
        ->assertSee('Alamat e-mel')
        ->assertDontSee('Log in to your account');
    $this->get(route('register'))->assertOk()->assertSee('Cipta akaun');
    $this->post(route('login.store'), ['email' => 'missing@example.test', 'password' => 'invalid'])
        ->assertSessionHasErrors(['email' => 'Maklumat log masuk tidak sepadan dengan rekod kami.']);
    $this->post(route('register.store'), [
        'name' => '',
        'email' => 'invalid',
        'password' => 'password',
        'password_confirmation' => 'different',
    ])->assertSessionHasErrors([
        'name' => 'Nama wajib diisi.',
        'email' => 'Alamat e-mel mesti alamat e-mel yang sah.',
        'password' => 'Pengesahan Kata laluan tidak sepadan.',
    ]);
});

test('native web session authentication invalidates a session after password rotation', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('profile.edit'))->assertOk();
    $oldSessionHash = session()->get('password_hash_web');
    expect($oldSessionHash)->toBeString();

    app(ResetUserPassword::class)->reset(User::query()->findOrFail($user->getKey()), [
        'password' => 'rotated-password',
        'password_confirmation' => 'rotated-password',
    ]);

    $this->actingAs($user->refresh())->withSession(['password_hash_web' => $oldSessionHash])
        ->get(route('profile.edit'))->assertRedirect(route('login'));
    $this->assertGuest();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'rotated-password'])
        ->assertSessionHasNoErrors();
    $this->get(route('profile.edit'))->assertOk();
    expect(session()->get('password_hash_web'))->toBeString()->not->toBe($oldSessionHash);
});
